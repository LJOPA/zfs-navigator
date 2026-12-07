<?php
// ZFS Navigator: pool health: status, operations, disk info and bays.
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

// --- Pool health ---------------------------------------------------------------------------
// health.php?pool=POOL: state, operations in progress (scrub/resilver, RAIDZ expansion, removal,
// trim, initialize), the vdev tree with every physical device drawn as its own cylinder, and
// I/O statistics. All of it comes from `zpool status -j` and `zpool iostat`, plus the base
// system's iostat(8) for each disk's busy %, glabel/geom for models and serials, and
// dmesg.boot for which controller channel (front bay) a disk is on. SMART data needs root,
// so it is not shown.

const RRDTOOL = '/usr/local/bin/rrdtool';
const RRD_DIR = '/var/db/zfs-navigator';            // filled once a minute by collect.php (cron)
const DMESG = '/var/run/dmesg.boot';
// Front bays of the TS-669, left to right, by AHCI channel.
const BAYS = ['ahcich0' => 1, 'ahcich1' => 2, 'ahcich2' => 3, 'ahcich3' => 4, 'ahcich4' => 5, 'ahcich5' => 6];
const REFRESH = [0, 60, 300];                     // ?every=N: reload the health page every N seconds
const RANGES = ['hour' => 3600, 'day' => 86400, 'week' => 7 * 86400, 'month' => 31 * 86400, 'year' => 366 * 86400];

function poolStatus(string $pool): ?array {
    [$rc, $out] = run(ZPOOL, ['status', '-j', '--json-int', '-p', '-t', '-i', '-s', $pool]);
    if ($rc !== 0) return null;
    $j = json_decode(implode("\n", $out), true, 64, JSON_BIGINT_AS_STRING);
    return $j['pools'][$pool] ?? null;
}

// The status/action/see/errors paragraphs of plain `zpool status -v`, which the JSON leaves out.
function statusText(string $pool): array {
    [, $out] = run(ZPOOL, ['status', '-v', $pool]);
    $sec = [];
    $key = null;
    foreach ($out as $l) {
        if (preg_match('/^ *(status|action|see|errors): ?(.*)$/', $l, $m)) $sec[$key = $m[1]] = $m[2];
        elseif ($key !== null && ($l === '' || $l[0] === "\t" || $l[0] === ' ')) $sec[$key] .= "\n" . trim($l);
        else $key = null;
    }
    return array_map('trim', $sec);
}

// Physical disks by provider name (ada0…): model, serial, size, rpm, controller channel, bay.
function diskInfo(): array {
    [, $out] = run('/sbin/geom', ['disk', 'list']);
    $disks = [];
    $cur = null;
    foreach ($out as $l) {
        if (preg_match('/^Geom name: (\S+)/', $l, $m)) { $cur = $m[1]; $disks[$cur] = ['model' => '', 'serial' => '', 'size' => 0, 'rpm' => '', 'at' => '', 'bay' => null]; }
        elseif ($cur && preg_match('/^\s+Mediasize: (\d+)/', $l, $m)) $disks[$cur]['size'] = (float)$m[1];
        elseif ($cur && preg_match('/^\s+descr: (.*)$/', $l, $m)) $disks[$cur]['model'] = trim($m[1]);
        elseif ($cur && preg_match('/^\s+ident: (.*)$/', $l, $m)) $disks[$cur]['serial'] = trim($m[1]) === '(null)' ? '' : trim($m[1]);
        elseif ($cur && preg_match('/^\s+rotationrate: (\S+)/', $l, $m)) $disks[$cur]['rpm'] = $m[1];
    }
    foreach (@file(DMESG) ?: [] as $l)
        if (preg_match('/^(\w+?\d+) at (\w+?\d+) bus/', $l, $m) && isset($disks[$m[1]])) {
            $disks[$m[1]]['at'] = $m[2];
            $disks[$m[1]]['bay'] = BAYS[$m[2]] ?? null;
        }
    return $disks;
}

// GEOM label (diskid/DISK-…, gpt/…) => the disk under it (ada5), so vdev paths map to disks.
function labelDisks(): array {
    $map = [];
    foreach (rows('/sbin/glabel', ['status', '-s']) as $r) {
        $f = preg_split('/\s+/', trim(implode(' ', $r)));
        if (count($f) >= 3) $map[$f[0]] = end($f);
    }
    return $map;
}

function diskOf(string $path, array $labels): string {
    $n = preg_replace('#^/dev/#', '', $path);
    return preg_replace('/(p\d+|s\d+[a-h]?)$/', '', $labels[$n] ?? $n);
}

// The vdev tree as groups: one per top-level vdev (its class, name, state, space and leaves),
// then any cache devices and spares. Leaves under replacing/spare vdevs are flattened, with a note.
function vdevGroups(array $st): array {
    $groups = [];
    $leaves = function (array $v, string $note = '') use (&$leaves): array {
        if (empty($v['vdevs'])) return [$v + ['note' => $note]];
        $out = [];
        $inner = in_array($v['vdev_type'], ['replacing', 'spare'], true) ? $v['vdev_type'] : $note;
        foreach ($v['vdevs'] as $c) $out = array_merge($out, $leaves($c, $inner));
        return $out;
    };
    $root = reset($st['vdevs']);
    foreach ($root['vdevs'] ?? [] as $v)
        $groups[] = ['class' => $v['class'] ?? 'normal', 'vdev' => $v, 'leaves' => $leaves($v)];
    foreach (['l2cache' => 'cache', 'spares' => 'spare'] as $key => $class)
        if (!empty($st[$key]))
            $groups[] = ['class' => $class, 'vdev' => null, 'leaves' => array_values($st[$key])];
    return $groups;
}

function vdevKind(array $g): string {
    $v = $g['vdev'];
    $n = count($g['leaves']);
    if ($v === null) return $g['class'] === 'cache' ? 'cache devices' : 'hot spares';
    if (preg_match('/^raidz(\d)/', $v['name'], $m))
        return "RAIDZ{$m[1]}, $n disks: survives " . ($m[1] == 1 ? '1 failure' : "{$m[1]} failures");
    if (preg_match('/^draid(\d)/', $v['name'], $m)) return "dRAID{$m[1]}, $n disks";
    if ($v['vdev_type'] === 'mirror') return "$n-way mirror: survives " . ($n - 1) . ' failure' . ($n > 2 ? 's' : '');
    return 'single disk: no redundancy';
}

const CLASS_NAMES = ['normal' => 'data', 'special' => 'special (metadata)', 'dedup' => 'dedup table',
                     'log' => 'log (SLOG)', 'cache' => 'cache (L2ARC)', 'spare' => 'spare'];

function stateColour(string $state): string {
    return ['ONLINE' => '#008000', 'DEGRADED' => '#cc9900', 'AVAIL' => '#008080', 'INUSE' => '#cc9900',
            'OFFLINE' => '#606060'][$state] ?? '#ff0000';
}

// How a disk's cylinder is coloured: by state, orange when online but with errors.
function diskLook(array $leaf): string {
    $errs = ($leaf['read_errors'] ?? 0) + ($leaf['write_errors'] ?? 0) + ($leaf['checksum_errors'] ?? 0);
    $s = $leaf['state'] ?? '';
    if ($s === 'ONLINE') return $errs ? 'err' : 'ok';
    if ($s === 'AVAIL') return 'spare';
    if ($s === 'OFFLINE') return 'off';
    if ($s === 'DEGRADED' || $s === 'INUSE') return 'warn';
    return 'bad';
}
const DISK_RGB = ['ok' => [0x00, 0x80, 0x00], 'err' => [0xff, 0x80, 0x00], 'warn' => [0xcc, 0x99, 0x00],
                  'bad' => [0xcc, 0x00, 0x00], 'off' => [0x70, 0x70, 0x70], 'spare' => [0x00, 0x80, 0x80]];

// One disk as a small cylinder drawn into $im with its top-left at ($x0, $y0): 64 px wide,
// $hp px tall (its size against the largest device), the bottom $fill % in its state colour
// (the vdev's allocated share, since ZFS spreads a vdev's data evenly over its disks), the rest
// pale. Shaded and outlined like the big cylinder, a column at a time, so the outline is exact;
// nothing outside the silhouette is touched. Its full height is diskHeight($hp).
const DISK_W = 64;
function diskHeight(int $hp): int { return $hp + 2 * 7 + 4; }
function drawDisk($im, int $x0, int $y0, int $hp, int $fill, string $look): void {
    $rx = 26; $ry = 7; $cx = 32;
    $top = $ry + 1; $bot = $top + $hp;
    $fy = $bot - $hp * $fill / 100;
    $black = imagecolorallocate($im, 0, 0, 0);
    $shade = fn(array $rgb, float $m) => imagecolorallocate($im, ...array_map(
        fn($v) => (int)max(0, min(255, $m <= 1 ? $v * $m : $v + (255 - $v) * ($m - 1))), $rgb));
    $rgb = DISK_RGB[$look];
    $pale = [0xf0, 0xf0, 0xe8];
    $row = fn(float $edge) => (int)ceil($edge - 0.5);
    for ($x = $cx - $rx; $x < $cx + $rx; $x++) {
        $u = ($x + 0.5 - $cx) / $rx;
        $dy = $ry * sqrt(max(0, 1 - $u * $u));
        $t = ($u + 1) / 2;
        $m = 0.6 + 0.55 * exp(-(($t - 0.35) / 0.3) ** 2);
        $y0r = $row($top - $dy); $y1 = $row($top + $dy); $yf = $row($fy + $dy); $yb = $row($bot + $dy) - 1;
        $X = $x0 + $x;
        imageline($im, $X, $y0 + $y0r, $X, $y0 + $y1 - 1, $shade($fill >= 100 ? $rgb : $pale, 0.9));   // lid
        if ($yf > $y1) imageline($im, $X, $y0 + $y1, $X, $y0 + $yf - 1, $shade($pale, $m));            // free
        if ($yb >= $yf) imageline($im, $X, $y0 + max($yf, $y1), $X, $y0 + $yb, $shade($rgb, $m));     // allocated
        imagesetpixel($im, $X, $y0 + $y0r, $black);
        imagesetpixel($im, $X, $y0 + $y1, $black);
        if ($fill > 0 && $fill < 100) imagesetpixel($im, $X, $y0 + $yf, $black);
        imagesetpixel($im, $X, $y0 + $yb, $black);
        if ($x === $cx - $rx || $x === $cx + $rx - 1) imageline($im, $X, $y0 + $y0r, $X, $y0 + $yb, $black);
    }
}

// A plain meter (no warning colours: a busy disk isn't a problem).
function meter(float $frac, string $col = '#000080', int $w = 60): string {
    $pct = (int)max(0, min(100, round(100 * $frac)));
    $fill = $pct > 0 ? "<td width=\"$pct%\" bgcolor=\"$col\"><img width=\"1\" height=\"8\" alt=\"\"></td>" : '';
    $rest = $pct < 100 ? '<td bgcolor="#ffffff"><img width="1" height="8" alt=""></td>' : '';
    return barFrame($fill . $rest, $w);
}

function rate($b): string { return is_numeric($b) ? size($b) . '/s' : '-'; }
function hms(float $s): string {
    $s = (int)max(0, round($s));
    return ($s >= 86400 ? intdiv($s, 86400) . 'd ' : '') . sprintf('%d:%02d:%02d', intdiv($s, 3600) % 24, intdiv($s, 60) % 60, $s % 60);
}

// Operations, running ones first: title, fraction done (null when not running or unknown),
// fraction scanned (scrub/resilver), lines of detail.
function poolOperations(array $st): array {
    $now = time();
    $ops = [];
    $add = function (string $title, ?float $frac, array $lines, bool $running, ?float $seen = null) use (&$ops) {
        $ops[] = ['title' => $title, 'frac' => $frac, 'lines' => $lines, 'running' => $running, 'seen' => $seen];
    };
    if ($s = $st['scan_stats'] ?? null) {
        $what = ['SCRUB' => 'Scrub', 'RESILVER' => 'Resilver', 'ERRORSCRUB' => 'Error scrub'][$s['function']] ?? ucfirst(strtolower($s['function']));
        $total = (float)$s['to_examine'];
        if ($s['state'] === 'SCANNING') {
            $paused = !empty($s['scrub_pause']);
            $elapsed = max(1, $now - $s['pass_start'] - ($s['scrub_spent_paused'] ?? 0));
            $issueRate = $s['issued'] / $elapsed;
            $scanRate = $s['bytes_per_scan'] / $elapsed;
            $left = $issueRate > 0 ? ($total - $s['issued']) / $issueRate : null;
            $lines = ['Started ' . when($s['start_time']) . ', ' . hms($now - $s['start_time']) . ' ago.',
                      'Scanned ' . size($s['examined']) . ' of ' . size($total) . ($paused ? '' : ' at ' . rate($scanRate))
                      . '; verified (issued) ' . size($s['issued']) . ($paused ? '' : ' at ' . rate($issueRate)) . '.',
                      ($s['function'] === 'RESILVER' ? 'Resilvered ' : 'Repaired ') . size($s['processed']) . ', '
                      . (int)$s['errors'] . ' errors so far.'];
            if ($paused) $lines[] = '<b>Paused</b> since ' . when($s['scrub_pause']) . '.';
            elseif ($left !== null) $lines[] = 'About <b>' . hms($left) . '</b> to go: done around ' . date('D H:i', (int)($now + $left)) . '.';
            $add("$what in progress", $total > 0 ? $s['issued'] / $total : null, $lines, true, $total > 0 ? $s['examined'] / $total : null);
        } else {
            $verb = $s['state'] === 'CANCELED' ? 'canceled' : 'finished';
            $add("Last " . strtolower($what), null, [ucfirst($verb) . ' ' . when($s['end_time']) . ' after ' . hms($s['end_time'] - $s['start_time'])
                      . ': ' . ($s['function'] === 'RESILVER' ? 'resilvered ' : 'repaired ') . size($s['processed'])
                      . ', ' . (int)$s['errors'] . ' errors.'], false);
        }
    }
    if ($e = $st['raidz_expand_stats'] ?? null) {
        $name = h($e['name'] ?? 'raidz');
        if ($e['state'] === 'EXPANDING') {
            $elapsed = max(1, $now - $e['start_time']);
            $r = $e['reflowed'] / $elapsed;
            $left = $r > 0 ? ($e['to_reflow'] - $e['reflowed']) / $r : null;
            $lines = ['Started ' . when($e['start_time']) . '. Copied ' . size($e['reflowed']) . ' of ' . size($e['to_reflow']) . ' at ' . rate($r) . '.'];
            if (!empty($e['waiting_for_resilver'])) $lines[] = 'Waiting for a resilver to finish.';
            elseif ($left !== null) $lines[] = 'About <b>' . hms($left) . '</b> to go.';
            $add("Expansion of $name in progress", $e['to_reflow'] > 0 ? $e['reflowed'] / $e['to_reflow'] : null, $lines, true);
        } else {
            $add("Last expansion of $name", null, ['Finished ' . when($e['end_time']) . ' after ' . hms($e['end_time'] - $e['start_time'])
                      . ': copied ' . size($e['reflowed']) . '.'], false);
        }
    }
    if ($r = $st['removal_stats'] ?? null) {
        $done = ($r['state'] ?? '') !== 'IN_PROGRESS' && ($r['state'] ?? '') !== 'SCANNING';
        $copied = (float)($r['copied'] ?? 0); $to = (float)($r['to_copy'] ?? 0);
        $add($done ? 'Last device removal' : 'Device removal in progress', $done || !$to ? null : $copied / $to,
             ['Copied ' . size($copied) . ' of ' . size($to) . (isset($r['start_time']) ? ', started ' . when($r['start_time']) : '') . '.'], !$done);
    }
    if (!empty($st['checkpoint_stats'])) $add('Checkpoint', null, ['The pool has a checkpoint: space it holds is not freed until it is discarded.'], false);
    // Per-device trim and initialize.
    $walk = function (array $v) use (&$walk, $add) {
        foreach (['init' => ['Initializing', 'initialized', 'to_initialize'], 'trim' => ['Trimming', 'trimmed', 'to_trim']] as $k => [$verb, $done, $est])
            if (in_array($v["{$k}_state"] ?? '', ['ACTIVE', 'SUSPENDED'], true)) {
                $frac = isset($v[$done], $v[$est]) && $v[$est] > 0 ? $v[$done] / $v[$est] : null;
                $add("$verb " . h($v['name']) .($v["{$k}_state"] === 'SUSPENDED' ? ' (suspended)' : ''), $frac,
                     isset($v[$done]) ? ['Done ' . size($v[$done]) . (isset($v[$est]) ? ' of ' . size($v[$est]) : '') . '.'] : [], true);
            }
        foreach ($v['vdevs'] ?? [] as $c) $walk($c);
    };
    foreach ($st['vdevs'] as $v) $walk($v);
    usort($ops, fn($a, $b) => $b['running'] <=> $a['running']);
    return $ops;
}

// A progress bar: done (dark) over scanned-but-not-yet-verified (light), with the % beside it.
function progress(float $done, ?float $seen = null): string {
    $d = (int)round(1000 * max(0, min(1, $done)));
    $s = (int)round(1000 * max(0, min(1, $seen ?? $done))) - $d;
    $cell = fn(int $w, string $c) => $w > 0 ? "<td width=\"" . ($w / 10) . "%\" bgcolor=\"$c\"><img width=\"1\" height=\"14\" alt=\"\"></td>" : '';
    return barFrame($cell($d, '#000080') . $cell(max(0, $s), '#8080c0') . $cell(1000 - $d - max(0, $s), '#ffffff'), 400) . ' <tt>' . number_format(100 * $done, 2) . '%</tt>';
}
