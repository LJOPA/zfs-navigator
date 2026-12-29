<?php
// ZFS Navigator: I/O history graphs (RRDtool).
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

// --- I/O history (RRDtool) ---
// collect.php runs each minute and fills RRD_DIR: disk-<serial>.rrd from each disk's running
// totals (iostat -I, stored as DERIVE, so RRDtool hands back per-second rates covering every
// minute), pool-<pool>.rrd from a 50-second `zpool iostat` sample (no running totals there),
// arc.rrd from the ARC's counters (sizes, and running totals of hits and misses), with the L2ARC's.
// The page draws them with `rrdtool graph` (?png=rrd&pool=P&g=GRAPH&r=RANGE) and takes each
// disk's newest minute for its busy meter.

const ARC_RRD = RRD_DIR . '/arc.rrd';
function poolRrd(string $pool): string { return RRD_DIR . '/pool-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $pool) . '.rrd'; }
function diskRrd(array $leaf): string {
    $id = $leaf['info']['serial'] ?? '' ?: $leaf['disk'];
    return RRD_DIR . '/disk-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $id) . '.rrd';
}

// A disk's newest complete minute as rates: busy %, bytes/s read and written. Null when its
// RRD is missing or has nothing from the last 3 minutes.
function diskRecent(string $file): ?array {
    if (!is_file($file)) return null;
    [$rc, $out] = run(RRDTOOL, ['fetch', $file, 'AVERAGE', '--start', '-300', '--end', 'now']);
    if ($rc || !$out) return null;
    $names = preg_split('/\s+/', trim($out[0]));
    foreach (array_reverse($out) as $l) {
        if (!preg_match('/^(\d+):\s*(.*)$/', $l, $m) || $m[1] < time() - 180) continue;
        $vals = preg_split('/\s+/', trim($m[2]));
        $v = count($vals) === count($names) ? array_combine($names, $vals) : null;   // PHP 8 throws on a mismatch
        if (!$v || !is_numeric($v['busyms'] ?? null) || is_nan((float)$v['busyms'])) continue;
        return ['busy' => min(100, $v['busyms'] / 10), 'rbw' => (float)$v['rbytes'], 'wbw' => (float)$v['wbytes']];
    }
    return null;
}

// The pool's leaves (from poolLeaves) with their disk, info, RRD file and latest sample.
function annotateLeaves(array $groups): array {
    $labels = labelDisks();
    $info = diskInfo();
    foreach ($groups as &$g)
        foreach ($g['leaves'] as &$l) {
            $l['disk'] = diskOf($l['path'] ?? $l['name'], $labels);
            $l['info'] = $info[$l['disk']] ?? null;
            $l['size'] = (float)($l['phys_space'] ?? $l['info']['size'] ?? 0);
            $l['rrd'] = $l['info'] ? diskRrd($l) : null;
            $l['label'] = ($l['info']['bay'] ?? null ? 'Bay ' . $l['info']['bay'] . ' ' : '') . $l['disk'];
        }
    return $groups;
}

// Pool operations, shaded behind every graph while they run (recorded by collect.php as 1/0).
const OP_SHADES = ['scrub' => ['Scrub', '#FFF0A0'], 'resilver' => ['Resilver', '#FFC8C8'], 'expand' => ['RAIDZ expansion', '#C8DCFF'],
                   'trim' => ['Trim', '#CCF0C4'], 'init' => ['Initialize', '#E6D4F2'], 'removal' => ['Device removal', '#F2DCC0']];

// Which operations ran at some point in the last $secs, so only those get a legend entry.
function opsInRange(string $pool, int $secs): array {
    static $memo = [];
    if (isset($memo["$pool/$secs"])) return $memo["$pool/$secs"];
    $file = poolRrd($pool);
    $found = [];
    [$rc, $out] = is_file($file) ? run(RRDTOOL, ['fetch', $file, 'MAX', '--start', "-$secs", '--end', 'now']) : [1, []];
    if (!$rc && $out) {
        $names = preg_split('/\s+/', trim($out[0]));
        foreach ($out as $l)
            if (preg_match('/^\d+:\s*(.*)$/', $l, $m))
                foreach (count($vals = preg_split('/\s+/', trim($m[1]))) === count($names) ? array_combine($names, $vals) : [] as $ds => $v)
                    if (isset(OP_SHADES[$ds]) && is_numeric($v) && $v > 0) $found[$ds] = true;
    }
    return $memo["$pool/$secs"] = array_keys(array_intersect_key(OP_SHADES, $found));
}

// Whether an RRD has a data source: one added in an update is missing until collect.php next runs.
function rrdHas(string $file, string $ds): bool {
    [$rc, $out] = run(RRDTOOL, ['lastupdate', $file]);
    return !$rc && in_array($ds, preg_split('/\s+/', trim($out[0] ?? '')), true);
}

// A pool's disk latency as `rrdtool graph` definitions for $v ('r' or 'w'). Time spent over requests
// (rms / rops) covers a span that was partly idle, where RRDtool drops the plain average (rlat) if
// over half is unknown. rlat stands in for history from before rms was kept, and for under 1 op/s,
// which zpool iostat rounds down to 0.
function latencyDefs(string $file, string $v): array {
    $f = str_replace(':', '\:', $file);
    if (!rrdHas($file, "{$v}ms")) return ["DEF:$v=$f:{$v}lat:AVERAGE"];
    return ["DEF:{$v}lat=$f:{$v}lat:AVERAGE", "DEF:{$v}ms=$f:{$v}ms:AVERAGE", "DEF:{$v}ops=$f:{$v}ops:AVERAGE",
            "CDEF:$v={$v}ms,UN,{$v}lat,{$v}ms,0,GT,{$v}ms,{$v}ops,/,{$v}lat,IF,IF"];
}

// Graphs in their groups on the page: the pool's own, the ARC's, the L2ARC's (with a cache device), then
// one line per disk.
const POOL_GRAPHS = ['space' => 'Space (raw)', 'bw' => 'Bandwidth', 'ops' => 'Operations', 'lat' => 'Disk latency'];
const ARC_GRAPHS = ['arcsize' => 'ARC size', 'archit' => 'ARC hit rate', 'arcreq' => 'ARC requests', 'arcmiss' => 'ARC misses'];
const L2_GRAPHS = ['l2size' => 'L2ARC size', 'l2rate' => 'L2ARC hit rate', 'l2req' => 'L2ARC requests', 'l2bw' => 'L2ARC bandwidth'];
const DISK_GRAPHS = ['dbusy' => 'Busy', 'dbw' => 'Bandwidth', 'dops' => 'Operations', 'dlat' => 'Average latency'];
const GRAPHS = POOL_GRAPHS + ARC_GRAPHS + L2_GRAPHS + DISK_GRAPHS;

// Plot widths in pixels: the most (and the default), and the least a chart may be asked to shrink to.
const PLOT_MAX = 720;
const PLOT_MIN = 300;

// `rrdtool graph` arguments for one graph, or null if its data isn't there. Pool graphs draw
// reads and writes as two lines; per-disk graphs are one line per disk in its bay order.
function graphArgs(string $pool, string $g, int $secs, array $leaves, int $plot = PLOT_MAX): ?array {
    global $BASE;
    $esc = fn(string $s) => str_replace(':', '\:', $s);
    $B = $BASE === 1024 ? 'iB' : 'B';                 // rrdtool's prefix (k, M, G…) + this
    // The axis itself can only say "7 T", so its title names the units.
    $axis = fn(string $what) => $what . ($BASE === 1024 ? ' (KiB, MiB, GiB)' : ' (kB, MB, GB)');
    $args = ['graph', '-', '--imgformat', 'PNG', '--start', "-$secs", '--end', 'now', '--width', (string)$plot, '--height', '200',
             '--title', $esc(GRAPHS[$g] . (isset(DISK_GRAPHS[$g]) ? ', per disk' : (isset((ARC_GRAPHS + L2_GRAPHS)[$g]) ? '' : " of $pool"))), '--base', (string)$BASE,
             '--color', 'BACK#C0C0C0', '--color', 'CANVAS#FFFFFF', '--color', 'SHADEA#FFFFFF', '--color', 'SHADEB#808080',
             '--color', 'FONT#000000', '--color', 'FRAME#000000', '--color', 'ARROW#000000', '--color', 'AXIS#000000',
             '--color', 'GRID#D8D8D8', '--color', 'MGRID#A0A0A0',
             '--font', 'DEFAULT:7:DejaVu Sans', '--font', 'LEGEND:7:DejaVu Sans Mono', '--font', 'TITLE:9:DejaVu Sans:Bold'];
    $poolFile = poolRrd($pool);
    $f = str_replace(':', '\:', $poolFile);
    // Operation shading: drawn first, so it sits behind everything; an INF-high area fills the
    // whole height wherever the operation's 1/0 is set.
    $ops = opsInRange($pool, $secs);
    foreach ($ops as $k => $op)
        array_push($args, "DEF:op$op=$f:$op:MAX", "CDEF:sh$op=op$op,0,GT,INF,UNKN,IF",
                   "AREA:sh$op" . OP_SHADES[$op][1] . ':' . $esc(OP_SHADES[$op][0]) . ($k === array_key_last($ops) ? '\l' : ''));
    $line = function (string $vname, string $col, string $label, string $fmt) {   // its avg/max/now legend
        return ["VDEF:{$vname}avg=$vname,AVERAGE", "VDEF:{$vname}max=$vname,MAXIMUM", "VDEF:{$vname}last=$vname,LAST",
                "GPRINT:{$vname}avg:avg $fmt", "GPRINT:{$vname}max:max $fmt", "GPRINT:{$vname}last:now $fmt\\l"];
    };
    $readWrite = function (string $r, string $w, string $unit, string $fmt) use ($f, $line) {   // two lines, both positive
        return ["DEF:r=$f:$r:AVERAGE", "DEF:w=$f:$w:AVERAGE", '--lower-limit', '0',
                'LINE1:r#00A000:Read ', ...$line('r', '', '', $fmt), 'LINE1:w#0000C0:Write', ...$line('w', '', '', $fmt),
                '--vertical-label', $unit];
    };
    if ($g === 'space' || $g === 'bw' || $g === 'ops' || $g === 'lat') {
        if (!is_file($poolFile)) return null;
        return array_merge($args, match ($g) {
            // --alt-autoscale-max: the axis ends just above the pool's size, not at the next round number
            'space' => ["DEF:a=$f:alloc:AVERAGE", "DEF:fr=$f:free:AVERAGE", '--lower-limit', '0', '--alt-autoscale-max', '--vertical-label', $axis('bytes'),
                        'AREA:a#000080:Allocated', ...$line('a', '', '', "%6.2lf %s$B"), 'STACK:fr#E0E0D080:Free     ', ...$line('fr', '', '', "%6.2lf %s$B")],
            'bw'  => $readWrite('rbw', 'wbw', $axis('bytes/s'), "%6.1lf %s$B/s"),
            'ops' => array_merge($readWrite('rops', 'wops', 'ops/s', '%6.0lf %s'), ['--base', '1000']),
            'lat' => [...latencyDefs($poolFile, 'r'), ...latencyDefs($poolFile, 'w'), '--lower-limit', '0', '--vertical-label', 'ms', '--base', '1000',
                      'LINE1:r#C00000:Read ', ...$line('r', '', '', '%6.1lf ms'), 'LINE1:w#0000C0:Write', ...$line('w', '', '', '%6.1lf ms')],
        });
    }
    if (isset((ARC_GRAPHS + L2_GRAPHS)[$g])) {
        if (!is_file(ARC_RRD)) return null;
        $a = str_replace(':', '\:', ARC_RRD);
        $def = fn(string ...$ds) => array_map(fn($d) => "DEF:$d=$a:$d:AVERAGE", $ds);
        // Hits over all requests of a kind (dd, dm), in %; unknown (a gap) without requests.
        $rate = fn(string $k) => ["CDEF:{$k}all={$k}hit,{$k}io,+,{$k}miss,+", "CDEF:$k={$k}all,0,GT,{$k}hit,{$k}all,/,100,*,UNKN,IF"];
        $bytes = "%6.2lf %s$B";
        $ops = '%6.1lf %s';
        return array_merge($args, ['--lower-limit', '0'], match ($g) {
            'arcsize' => [...$def('size', 'data', 'meta', 'target', 'max', 'ram'), 'CDEF:other=size,data,-,meta,-,0,MAX',
                          '--alt-autoscale-max', '--vertical-label', $axis('bytes'),
                          'AREA:data#000080:Data    ', ...$line('data', '', '', $bytes),
                          'STACK:meta#4090D0:Metadata', ...$line('meta', '', '', $bytes),
                          'STACK:other#B0D0E8:Other   ', ...$line('other', '', '', $bytes),
                          'LINE1:target#FF8000:Target  ', ...$line('target', '', '', $bytes),
                          'LINE1:max#C00000:Maximum ', ...$line('max', '', '', $bytes),
                          'LINE1:ram#000000:RAM     ', ...$line('ram', '', '', $bytes)],
            'archit' => [...$def('ddhit', 'ddio', 'ddmiss', 'dmhit', 'dmio', 'dmmiss'), ...$rate('dd'), ...$rate('dm'),
                         '--upper-limit', '100', '--rigid', '--base', '1000', '--vertical-label', '%',
                         'LINE1:dd#0000C0:Data    ', ...$line('dd', '', '', '%5.1lf%%'),
                         'LINE1:dm#00A000:Metadata', ...$line('dm', '', '', '%5.1lf%%')],
            'arcreq' => [...$def('ddhit', 'ddio', 'ddmiss', 'dmhit', 'dmio', 'dmmiss'),
                         'CDEF:miss=ddmiss,dmmiss,+', 'CDEF:wait=ddio,dmio,+', 'CDEF:hit=ddhit,dmhit,+',
                         '--base', '1000', '--vertical-label', 'requests/s',
                         'AREA:miss#C00000:Misses   ', ...$line('miss', '', '', $ops),
                         'STACK:wait#FFC000:In flight', ...$line('wait', '', '', $ops),
                         'STACK:hit#80C880:Hits     ', ...$line('hit', '', '', $ops)],
            'arcmiss' => [...$def('ddmiss', 'dmmiss', 'pdmiss', 'pmmiss'), 'CDEF:pf=pdmiss,pmmiss,+',
                          '--base', '1000', '--vertical-label', 'misses/s',
                          'LINE1:ddmiss#0000C0:Data    ', ...$line('ddmiss', '', '', $ops),
                          'LINE1:dmmiss#00A000:Metadata', ...$line('dmmiss', '', '', $ops),
                          'LINE1:pf#FF8000:Prefetch', ...$line('pf', '', '', $ops)],
            'l2size' => [...$def('l2size', 'l2asize'), '--vertical-label', $axis('bytes'),
                         'AREA:l2asize#4090D0:On the device', ...$line('l2asize', '', '', $bytes),
                         'LINE1:l2size#000080:Uncompressed ', ...$line('l2size', '', '', $bytes)],
            'l2rate' => [...$def('l2hit', 'l2miss'), 'CDEF:all=l2hit,l2miss,+', 'CDEF:rate=all,0,GT,l2hit,all,/,100,*,UNKN,IF',
                         '--upper-limit', '100', '--rigid', '--base', '1000', '--vertical-label', '%',
                         'LINE1:rate#0000C0:Hit rate', ...$line('rate', '', '', '%5.1lf%%')],
            'l2req' => [...$def('l2hit', 'l2miss'), '--base', '1000', '--vertical-label', 'requests/s',
                        'AREA:l2hit#80C880:Hits  ', ...$line('l2hit', '', '', $ops),
                        'STACK:l2miss#C00000:Misses', ...$line('l2miss', '', '', $ops)],
            'l2bw' => [...$def('l2rd', 'l2wr'), '--vertical-label', $axis('bytes/s'),
                       'LINE1:l2rd#00A000:Read ', ...$line('l2rd', '', '', "%6.1lf %s$B/s"),
                       'LINE1:l2wr#0000C0:Write', ...$line('l2wr', '', '', "%6.1lf %s$B/s")],
        });
    }
    // Disks: rates from the DERIVE totals. Busy is busy ms per second / 10; latency is service
    // ms per request, over reads and writes together (iostat -I has no split).
    if (!isset(DISK_GRAPHS[$g])) return null;
    $out = ['--lower-limit', '0', '--vertical-label', ['dbusy' => '%', 'dbw' => $axis('bytes/s'), 'dops' => 'ops/s', 'dlat' => 'ms'][$g]];
    if ($g === 'dbusy') array_push($out, '--upper-limit', '100', '--rigid');
    if ($g !== 'dbw') array_push($out, '--base', '1000');
    $fmt = ['dbusy' => '%5.1lf%%', 'dbw' => "%6.1lf %s$B/s", 'dops' => '%6.0lf', 'dlat' => '%6.1lf ms'][$g];
    $width = max(array_map(fn($l) => strlen($l['label']), $leaves) ?: [1]);
    $n = 0;
    foreach ($leaves as $i => $l) {
        if (!$l['rrd'] || !is_file($l['rrd'])) continue;
        $file = str_replace(':', '\:', $l['rrd']);
        array_push($out, ...match ($g) {
            'dbusy' => ["DEF:b$i=$file:busyms:AVERAGE", "CDEF:d$i=b$i,10,/,100,MIN"],
            'dbw'   => ["DEF:r$i=$file:rbytes:AVERAGE", "DEF:w$i=$file:wbytes:AVERAGE", "CDEF:d$i=r$i,w$i,+"],
            'dops'  => ["DEF:r$i=$file:rops:AVERAGE", "DEF:w$i=$file:wops:AVERAGE", "CDEF:d$i=r$i,w$i,+"],
            'dlat'  => ["DEF:s$i=$file:svcms:AVERAGE", "DEF:r$i=$file:rops:AVERAGE", "DEF:w$i=$file:wops:AVERAGE",
                        "CDEF:o$i=r$i,w$i,+", "CDEF:d$i=s$i,o$i,0,EQ,UNKN,o$i,IF,/"],
        });
        $out[] = "LINE1:d$i" . DS_COLORS[$n++ % count(DS_COLORS)] . ':' . $esc(str_pad($l['label'], $width));
        array_push($out, ...$line("d$i", '', '', $fmt));
    }
    return $n ? array_merge($args, $out) : null;
}
