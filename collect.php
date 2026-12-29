<?php
// ZFS Navigator collector, run once a minute by cron as www; fills RRD files in RRD_DIR for the
// health page's graphs.
//   disk-<serial>.rrd the disk's running totals since boot from `iostat -x -I` (requests, bytes,
//                     service time, busy time), read instantly and stored as DERIVE, so RRDtool
//                     turns them into rates over the whole minute with no gaps; plus queue length.
//                     Named by serial so a disk keeps its history if it moves bay or name.
//   pool-<pool>.rrd   raw alloc/free, ops, bandwidth, disk latency and total wait, sampled over
//                     50 s with `zpool iostat` (it has no running totals), stored as averages;
//                     plus 1/0 for each operation running at the sample's start (from
//                     `zpool status -j`), which the page shades behind its graphs. Latency is also
//                     kept times operations (rms, wms), so an idle minute counts as 0, not unknown.
//   arc.rrd           the ARC (ZFS's read cache in memory, one for all pools) and the L2ARC (its second
//                     level, on cache devices): their sizes now and the system's RAM, and their
//                     running totals of hits and misses since boot, stored as DERIVE like the disks'.
//   hostname          the host's full name from DNS, refreshed hourly, for the pages' header
//                     (so no page load waits on a DNS lookup).
// Read-only towards ZFS: runs only `zpool list/iostat`, iostat, geom and sysctl.

const RRD_DIR = '/var/db/zfs-navigator';
const RRDTOOL = '/usr/local/bin/rrdtool';
const ZPOOL = '/sbin/zpool';
const IOSTAT = '/usr/sbin/iostat';
const SAMPLE = 50;                       // seconds of each minute the pool sample covers

const POOL_DS = ['alloc' => 'GAUGE', 'free' => 'GAUGE', 'rops' => 'GAUGE', 'wops' => 'GAUGE', 'rbw' => 'GAUGE',
                 'wbw' => 'GAUGE', 'rlat' => 'GAUGE', 'wlat' => 'GAUGE', 'rwait' => 'GAUGE', 'wwait' => 'GAUGE',
                 // Operations (added later: older files get them by ensureDs(), at the end, in this order).
                 'scrub' => 'GAUGE', 'resilver' => 'GAUGE', 'expand' => 'GAUGE', 'trim' => 'GAUGE',
                 'init' => 'GAUGE', 'removal' => 'GAUGE',
                 // Disk latency x operations, ms per second (added later still): averaged over any span
                 // and divided by the average operations, it gives the latency per request.
                 'rms' => 'GAUGE', 'wms' => 'GAUGE'];
const OPS = ['scrub', 'resilver', 'expand', 'trim', 'init', 'removal'];
// Disk totals (DERIVE: per-second rates; a reboot's reset to zero reads as unknown, not negative):
// requests, bytes, service time and busy time in ms. qlen is the queue length right now.
const DISK_DS = ['rops' => 'DERIVE', 'wops' => 'DERIVE', 'rbytes' => 'DERIVE', 'wbytes' => 'DERIVE',
                 'svcms' => 'DERIVE', 'busyms' => 'DERIVE', 'qlen' => 'GAUGE'];
// The ARC, from sysctl kstat.zfs.misc.arcstats: [data source => [type, counter]]. Sizes in bytes (max is the
// most it may grow to, target what ZFS is aiming for now), then requests since boot: d = demand (something
// asked for the block), p = prefetch (ZFS read ahead), d/m = data/metadata, then hit, iohit (the block
// was already on its way from disk) or miss. ram is all of the system's memory. l2*: the L2ARC, all zero
// without a cache device: bytes held uncompressed and on the device, hits, misses, bytes read and written.
const ARC_DS = ['size' => ['GAUGE', 'size'], 'target' => ['GAUGE', 'c'], 'max' => ['GAUGE', 'c_max'],
                'ram' => ['GAUGE', 'memory_all_bytes'],
                'data' => ['GAUGE', 'data_size'], 'meta' => ['GAUGE', 'metadata_size'],
                'ddhit' => ['DERIVE', 'demand_data_hits'], 'ddio' => ['DERIVE', 'demand_data_iohits'], 'ddmiss' => ['DERIVE', 'demand_data_misses'],
                'dmhit' => ['DERIVE', 'demand_metadata_hits'], 'dmio' => ['DERIVE', 'demand_metadata_iohits'], 'dmmiss' => ['DERIVE', 'demand_metadata_misses'],
                'pdhit' => ['DERIVE', 'prefetch_data_hits'], 'pdio' => ['DERIVE', 'prefetch_data_iohits'], 'pdmiss' => ['DERIVE', 'prefetch_data_misses'],
                'pmhit' => ['DERIVE', 'prefetch_metadata_hits'], 'pmio' => ['DERIVE', 'prefetch_metadata_iohits'], 'pmmiss' => ['DERIVE', 'prefetch_metadata_misses'],
                'l2size' => ['GAUGE', 'l2_size'], 'l2asize' => ['GAUGE', 'l2_asize'], 'l2hit' => ['DERIVE', 'l2_hits'], 'l2miss' => ['DERIVE', 'l2_misses'],
                'l2rd' => ['DERIVE', 'l2_read_bytes'], 'l2wr' => ['DERIVE', 'l2_write_bytes']];

// Step 60 s; kept: minutes for 2 days, 5 minutes for 2 weeks, hours for 2 months, days for 5 years.
function create(string $file, array $ds): void {
    if (is_file($file)) return;
    $args = ['create', $file, '--step', '60'];
    foreach ($ds as $d => $type) $args[] = "DS:$d:$type:180:0:U";
    foreach (['AVERAGE', 'MAX'] as $cf)
        foreach ([[1, 2880], [5, 4032], [60, 1488], [1440, 1830]] as [$steps, $rows])
            $args[] = "RRA:$cf:0.5:$steps:$rows";
    exec(RRDTOOL . ' ' . implode(' ', array_map('escapeshellarg', $args)), $out, $rc);
    if ($rc) fwrite(STDERR, "rrdtool create $file failed\n");
}

// Add any of $ds missing from an existing RRD (rrdtool tune appends them, keeping its history).
function ensureDs(string $file, array $ds): void {
    exec(RRDTOOL . ' info ' . escapeshellarg($file), $out, $rc);
    if ($rc) return;
    $have = [];
    foreach ($out as $l) if (preg_match('/^ds\[([^\]]+)\]\.index/', $l, $m)) $have[$m[1]] = true;
    $add = [];
    foreach ($ds as $d => $type) if (!isset($have[$d])) $add[] = "DS:$d:$type:180:0:U";
    if ($add) exec(RRDTOOL . ' tune ' . escapeshellarg($file) . ' ' . implode(' ', array_map('escapeshellarg', $add)));
}

// Which operations are running on $pool: [op => 1 or 0], in OPS order. A paused scrub counts as not running.
function poolOps(string $pool): array {
    $ops = array_fill_keys(OPS, 0);
    exec(ZPOOL . ' status -j --json-int -p -t -i ' . escapeshellarg($pool) . ' 2>/dev/null', $out, $rc);
    $st = $rc ? null : (json_decode(implode("\n", $out), true, 64, JSON_BIGINT_AS_STRING)['pools'][$pool] ?? null);
    if (!$st) return array_fill_keys(OPS, 'U');
    $scan = $st['scan_stats'] ?? [];
    if (($scan['state'] ?? '') === 'SCANNING' && empty($scan['scrub_pause']))
        $ops[$scan['function'] === 'RESILVER' ? 'resilver' : 'scrub'] = 1;
    if (($st['raidz_expand_stats']['state'] ?? '') === 'EXPANDING') $ops['expand'] = 1;
    if (in_array($st['removal_stats']['state'] ?? '', ['IN_PROGRESS', 'SCANNING'], true)) $ops['removal'] = 1;
    $walk = function (array $v) use (&$walk, &$ops) {
        if (($v['trim_state'] ?? '') === 'ACTIVE') $ops['trim'] = 1;
        if (($v['init_state'] ?? '') === 'ACTIVE') $ops['init'] = 1;
        foreach ($v['vdevs'] ?? [] as $c) $walk($c);
    };
    foreach ($st['vdevs'] ?? [] as $v) $walk($v);
    return $ops;
}

function update(string $file, array $vals): void {
    // Whole floats as plain digits: PHP would print a big one as 1.0E+15, which DERIVE rejects.
    $v = implode(':', array_map(fn($x) => !is_numeric($x) ? 'U' : (is_float($x) && floor($x) == $x ? sprintf('%.0f', $x) : $x), $vals));
    exec(RRDTOOL . ' update ' . escapeshellarg($file) . ' ' . escapeshellarg("N:$v"), $out, $rc);
    if ($rc) fwrite(STDERR, "rrdtool update $file failed\n");
}

function safe(string $s): string { return preg_replace('/[^A-Za-z0-9_.-]/', '_', $s); }

if (!is_dir(RRD_DIR) && !mkdir(RRD_DIR, 0755, true)) { fwrite(STDERR, "no " . RRD_DIR . "\n"); exit(1); }

// Disks and their serials.
$disks = preg_split('/\s+/', trim((string)shell_exec('/sbin/sysctl -n kern.disks')), -1, PREG_SPLIT_NO_EMPTY);
$serial = [];
$cur = null;
foreach (explode("\n", (string)shell_exec('/sbin/geom disk list 2>/dev/null')) as $l) {
    if (preg_match('/^Geom name: (\S+)/', $l, $m)) $cur = $m[1];
    elseif ($cur && preg_match('/^\s+ident: (\S+)/', $l, $m) && $m[1] !== '(null)') $serial[$cur] = $m[1];
}
$pools = array_filter(explode("\n", (string)shell_exec(ZPOOL . ' list -H -o name 2>/dev/null')), 'strlen');

// Start the pool samplers (they report after SAMPLE seconds), noting what's running as they start …
$procs = $running = [];
foreach ($pools as $p) {
    $running[$p] = poolOps($p);
    $procs[$p] = popen(ZPOOL . ' iostat -H -p -l ' . escapeshellarg($p) . ' ' . SAMPLE . ' 2 2>/dev/null', 'r');
}

// … and meanwhile record the disks' totals. iostat -x -I: device r/i w/i kr/i kw/i qlen
// tsvc_t/i (seconds) sb/i (seconds busy), all since boot. DERIVE takes integers only.
if ($disks) {
    foreach (explode("\n", (string)shell_exec(IOSTAT . ' -x -I -d ' . implode(' ', array_map('escapeshellarg', $disks)) . ' 2>/dev/null')) as $l) {
        $f = preg_split('/\s+/', trim($l));
        if (count($f) < 8 || !in_array($f[0], $disks, true)) continue;
        $file = RRD_DIR . '/disk-' . safe($serial[$f[0]] ?? $f[0]) . '.rrd';
        create($file, DISK_DS);
        update($file, [round($f[1]), round($f[2]), round($f[3] * 1024), round($f[4] * 1024),
                       round($f[6] * 1000), round($f[7] * 1000), $f[5]]);
    }
}

// The ARC's and L2ARC's sizes and totals.
$arc = [];
foreach (explode("\n", (string)shell_exec('/sbin/sysctl kstat.zfs.misc.arcstats 2>/dev/null')) as $l)
    if (preg_match('/^kstat\.zfs\.misc\.arcstats\.(\w+): (\d+)$/', $l, $m)) $arc[$m[1]] = $m[2];
if ($arc) {
    $file = RRD_DIR . '/arc.rrd';
    $ds = array_map(fn($d) => $d[0], ARC_DS);
    create($file, $ds);
    ensureDs($file, $ds);
    update($file, array_map(fn($d) => $arc[$d[1]] ?? 'U', array_values(ARC_DS)));
}

// -H without -v: one line per report; the second is the sample. Columns: name alloc free
// rops wops rbw wbw, total_wait r w, disk_wait r w, … (waits in ns, stored as ms).
foreach ($procs as $pool => $fh) {
    $lines = [];
    while (($l = fgets($fh)) !== false) $lines[] = rtrim($l, "\n");
    pclose($fh);
    $f = isset($lines[1]) ? explode("\t", $lines[1]) : [];
    if (count($f) < 11 || $f[0] !== $pool) continue;
    $ms = fn($ns) => is_numeric($ns) ? $ns / 1e6 : 'U';
    // No requests: no latency ('-'), but no time spent either.
    $spent = fn($ops, $ns) => is_numeric($ns) ? $ops * $ns / 1e6 : ((float)$ops == 0 ? 0 : 'U');
    $file = RRD_DIR . '/pool-' . safe($pool) . '.rrd';
    create($file, POOL_DS);
    ensureDs($file, POOL_DS);
    update($file, [$f[1], $f[2], $f[3], $f[4], $f[5], $f[6], $ms($f[9]), $ms($f[10]), $ms($f[7]), $ms($f[8]),
                   ...array_values($running[$pool]), $spent($f[3], $f[9]), $spent($f[4], $f[10])]);
}

// The full host name, looked up here, after the samples, at most once an hour.
$named = RRD_DIR . '/hostname';
if (!is_file($named) || filemtime($named) < time() - 3600) {
    $short = gethostname();
    $ip = gethostbyname($short);               // the name itself when it doesn't resolve
    $full = $ip !== $short ? gethostbyaddr($ip) : false;
    $tmp = "$named." . getmypid();
    if (file_put_contents($tmp, (is_string($full) && str_starts_with($full, "$short.") ? $full : $short) . "\n") !== false)
        rename($tmp, $named);
}
