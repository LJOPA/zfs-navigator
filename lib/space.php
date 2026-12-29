<?php
// ZFS Navigator: space accounting and RAIDZ expansion.
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

// --- Space accounting and RAIDZ expansion -------------------------------------------
// ZFS reports dataset space "deflated": raw (on-disk, parity included) bytes times the
// vdev's deflate ratio, the data share of a 128K block (in 512ths). That ratio is fixed when
// the vdev is created and is NOT updated by RAIDZ expansion, while blocks written after an
// expansion are stored at the wider (better) ratio. So after an expansion `zfs list`
// understates free space, and counts newly written data low. Raw bytes stay exact, so the
// charts divide deflated figures by the vdev's ratio to get back to raw, and free space is
// worked out at the current width.

// Data share of a 128K block on a RAIDZ vdev, in 512ths: vdev_raidz_asize() and
// vdev_deflate_ratio in OpenZFS.
function raidzRatio(int $width, int $parity, int $ashift): int {
    $s = ((131072 - 1) >> $ashift) + 1;
    $a = $s + $parity * intdiv($s + $width - $parity - 1, $width - $parity);
    $a = intdiv($a + $parity, $parity + 1) * ($parity + 1);
    return intdiv(131072, ($a << $ashift) >> 9);
}

// A pool's space: raw size and free, the deflate ratio ZFS counts with ('old'), free space
// for new data at the current geometry ('free', slop taken off like ZFS does), ZFS's own
// figure ('zfsFree') and any expanded RAIDZ vdevs. Null if the vdevs can't be read.
// $status is poolStatus(): with it, only normal, special and dedup vdevs count, since log
// (and cache) space isn't part of the pool's size; without it, every top-level vdev does.
function geometry(string $pool, float $zfsFree, ?array $status): ?array {
    $get = rows(ZPOOL, ['get', '-Hp', '-o', 'name,property,value', 'parent,parity,numchildren,ashift,size', $pool, 'all-vdevs']);
    [$rc, $out] = run(ZPOOL, ['list', '-Hpv', '-o', 'name,size,free', $pool]);
    return geometryOf($pool, $zfsFree, $get, $rc === 0 ? $out : [], $status);
}

// geometry() from `zpool get` rows and `zpool list -Hpv` lines.
function geometryOf(string $pool, float $zfsFree, array $get, array $listLines, ?array $status): ?array {
    $props = [];
    foreach ($get as $r)
        if (count($r) === 3) $props[$r[0]][$r[1]] = $r[2];
    $classes = null;                              // top-level vdev => allocation class
    if (!empty($status['vdevs'])) {
        $classes = [];
        foreach (reset($status['vdevs'])['vdevs'] ?? [] as $name => $v) $classes[$name] = $v['class'] ?? 'normal';
    }
    $list = [];
    foreach ($listLines as $line) {
        $f = explode("\t", ltrim($line, "\t"));
        if (count($f) >= 3) $list[$f[0]] = $f;
    }
    $raw = $rawFree = $defl = $freeOld = $freeNew = 0;
    $expanded = [];
    foreach ($props as $name => $p) {
        if (($p['parent'] ?? '') !== $pool || !isset($list[$name]) || !is_numeric($list[$name][1])) continue;
        if ($classes !== null && !in_array($classes[$name] ?? '', ['normal', 'special', 'dedup'], true)) continue;
        [, $size, $free] = $list[$name];
        if ($size <= 0 || !is_numeric($p['size'] ?? '')) continue;
        $old = $p['size'] / $size;
        $new = $old;
        if (str_starts_with($name, 'raidz')) {
            $w = (int)$p['numchildren']; $par = (int)$p['parity']; $ash = (int)$p['ashift'];
            $now = raidzRatio($w, $par, $ash);
            $was = (int)round($old * 512);
            if ($now !== $was) {
                $new = $now / 512;
                $from = [];
                for ($x = $par + 1; $x < $w; $x++) if (raidzRatio($x, $par, $ash) === $was) $from[] = $x;
                $expanded[] = ['name' => $name, 'from' => count($from) === 1 ? $from[0] : null, 'to' => $w,
                               'old' => $old, 'new' => $new];
            }
        }
        $raw += $size; $rawFree += $free; $defl += $p['size'];
        $freeOld += $free * $old; $freeNew += $free * $new;
    }
    if ($raw <= 0) return null;
    $slop = max(0, $freeOld - $zfsFree);
    return ['raw' => $raw, 'rawFree' => $rawFree, 'old' => $defl / $raw, 'free' => max(0, $freeNew - $slop),
            'zfsFree' => $zfsFree, 'expanded' => $expanded];
}

function geo(string $ds): array {
    global $GEO;
    return $GEO[explode('/', $ds)[0]];
}

// Raw bytes behind a deflated ZFS figure.
function rawBytes(string $ds, float $bytes): float { return $bytes / geo($ds)['old']; }

// How much its own quotas and its parents' leave a dataset, or INF without any.
function quotaRoom(string $ds): float {
    global $datasets;
    static $by = null;
    $by ??= array_column($datasets, null, 0);
    $room = INF;
    $row = $by[$ds] ?? null;
    if ($row && (float)$row[10] > 0) $room = (float)$row[10] - (float)$row[4];       // refquota: what it refers to
    for ($name = $ds; $name !== ''; $name = substr($name, 0, (int)strrpos($name, '/'))) {
        $row = $by[$name] ?? null;
        if ($row && (float)$row[9] > 0) $room = min($room, (float)$row[9] - (float)$row[2]);   // quota: all it uses
    }
    return max(0, $room);
}

// Whether a quota, rather than the pool, limits a dataset's free space. A figure below the pool's doesn't
// tell: zfs reads the datasets one after another, so while the pool is written to they differ slightly.
function quotaLimited(string $ds): bool { return quotaRoom($ds) < geo($ds)['zfsFree']; }

// A dataset's free space for new data: the corrected pool figure, unless a quota (or the
// parent's) holds it below what the pool has.
function realFree(string $ds, float $avail): float {
    return quotaLimited($ds) ? $avail : geo($ds)['free'];
}

// The same in raw bytes, for charts.
function rawFreeOf(string $ds, float $avail): float {
    $g = geo($ds);
    return quotaLimited($ds) ? $avail / $g['old'] : $g['rawFree'];
}

function expansionNote(string $pool): string {
    global $GEO;
    $g = $GEO[$pool] ?? null;
    if (!$g || !$g['expanded']) return '';
    $parts = [];
    foreach ($g['expanded'] as $e)
        $parts[] = h($e['name']) . ' was expanded' . ($e['from'] ? " from {$e['from']}" : '') . " to {$e['to']} disks";
    $e = $g['expanded'][0];
    $s = fn($b) => str_replace('&nbsp;', ' ', size($b));
    return note('<b>RAIDZ expansion:</b> in ' . h($pool) . ', ' . implode('; ', $parts) . '. '
         . sprintf('ZFS still counts all space at the old data share (%.1f%% of raw) and so reports %s free, '
                 . 'but new data is stored at the current share (%.1f%%), so about <b>%s</b> is really free. ',
                   100 * $e['old'], $s($g['zfsFree']), 100 * $e['new'], $s($g['free']))
         . sprintf('Dataset sizes are ZFS\'s own figures, which count data written since the expansion about %.0f%% low. ',
                   100 * (1 - $e['old'] / $e['new']))
         . 'Shares and chart sizes use raw disk space, which is exact.');
}

// Dataset colours, shared by the cylinder and the coverage charts: siblings (children of one parent)
// take palette colours in order of size, largest first; a pool's root is grey.
const DS_COLORS = ['#000080', '#800000', '#008080', '#808000', '#800080', '#008000', '#0000ff', '#ff6600', '#990066', '#336699'];
function dsColour(string $ds, array $datasets): string {
    $i = strrpos($ds, '/');
    if ($i === false) return '#808080';
    $parent = substr($ds, 0, $i);
    $sibs = array_values(array_filter($datasets, fn($d) => ($j = strrpos($d[0], '/')) !== false && substr($d[0], 0, $j) === $parent));
    usort($sibs, fn($a, $b) => $b[2] <=> $a[2]);
    $n = array_search($ds, array_column($sibs, 0), true);
    return DS_COLORS[($n === false ? 0 : $n) % count(DS_COLORS)];
}
