<?php
// ZFS Navigator: the ARC (ZFS's read cache in memory) as it is now, for the health page.
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

const SYSCTL = '/sbin/sysctl';

// The kernel's ARC counters, [name => value]; empty if they can't be read.
function arcStats(): array {
    [$rc, $out] = run(SYSCTL, ['kstat.zfs.misc.arcstats']);
    $st = [];
    if (!$rc)
        foreach ($out as $l)
            if (preg_match('/^kstat\.zfs\.misc\.arcstats\.(\w+): (\d+)$/', $l, $m)) $st[$m[1]] = (float)$m[2];
    return $st;
}

// The hit rate since boot of one kind of request (such as demand_data), or null without any.
function arcHitRate(array $st, string $kind): ?float {
    $hits = $st["{$kind}_hits"] ?? 0;
    $all = $hits + ($st["{$kind}_iohits"] ?? 0) + ($st["{$kind}_misses"] ?? 0);
    return $all > 0 ? $hits / $all : null;
}

// A small table: how full the ARC is, what's in it, what compression saves, and its hit rate since boot.
function arcSummary(): string {
    $st = arcStats();
    if (!isset($st['size'], $st['c'], $st['c_max']) || $st['c_max'] <= 0) return '';
    $data = $st['data_size'] ?? 0;
    $meta = $st['metadata_size'] ?? 0;
    $rows = [
        'Size' => progress($st['size'] / $st['c_max']) . '<br>' . size($st['size']) . ' of at most ' . size($st['c_max'])
                . '; target now ' . size($st['c']),
        'Holds' => size($data) . ' data, ' . size($meta) . ' metadata, ' . size(max(0, $st['size'] - $data - $meta)) . ' other',
    ];
    if (($st['compressed_size'] ?? 0) > 0 && isset($st['uncompressed_size']))
        $rows['Compression'] = size($st['uncompressed_size']) . ' of blocks kept in ' . size($st['compressed_size'])
                             . ' (' . number_format($st['uncompressed_size'] / $st['compressed_size'], 2) . '&times;)';
    $rates = [];
    foreach (['demand_data' => 'data', 'demand_metadata' => 'metadata'] as $kind => $label)
        if (($r = arcHitRate($st, $kind)) !== null) $rates[] = number_format(100 * $r, 1) . "% $label";
    if ($rates) $rows['Hit rate since boot'] = implode(', ', $rates);
    $html = TABLE . '>';
    $i = 0;
    foreach ($rows as $name => $value)
        $html .= '<tr bgcolor="' . shade($i++) . "\"><td valign=\"top\" nowrap><b>$name</b></td><td>$value</td></tr>\n";
    return $html . TABLE_END . '<br>';
}
