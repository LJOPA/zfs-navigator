<?php
// ZFS Navigator: the ARC (ZFS's read cache in memory) and L2ARC (on cache devices) as they are now, for the health page.
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

const SYSCTL = '/sbin/sysctl';

// The kernel's ARC counters, [name => value]; empty if they can't be read.
function arcStats(): array {
    static $st = null;
    if ($st !== null) return $st;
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

// Whether there is an L2ARC, or was since boot: without a cache device its counters all stay 0.
function hasL2(array $st): bool {
    foreach (['l2_size', 'l2_asize', 'l2_hits', 'l2_misses', 'l2_write_bytes'] as $k) if (($st[$k] ?? 0) > 0) return true;
    return false;
}

// [heading => value (HTML)] as a table, with some space below it.
function summaryTable(array $rows): string {
    $html = TABLE . '>';
    $i = 0;
    foreach ($rows as $name => $value)
        $html .= '<tr bgcolor="' . shade($i++) . "\"><td valign=\"top\" nowrap><b>$name</b></td><td>$value</td></tr>\n";
    return $html . TABLE_END . '<br>';
}

// A small table: how full the ARC is, what's in it, what compression saves, and its hit rate since boot.
function arcSummary(): string {
    $st = arcStats();
    if (!isset($st['size'], $st['c'], $st['c_max']) || $st['c_max'] <= 0) return '';
    $data = $st['data_size'] ?? 0;
    $meta = $st['metadata_size'] ?? 0;
    $ram = ($st['memory_all_bytes'] ?? 0) ?: $st['c_max'];
    $rows = [
        // The bar is all of the RAM; its lighter part is what the ARC may still grow into.
        'Size' => progress($st['size'] / $ram, $st['c_max'] / $ram) . ' of RAM<br>' . size($st['size']) . ' of at most ' . size($st['c_max'])
                . '; target now ' . size($st['c']),
        'System RAM' => size($ram),
        'Holds' => size($data) . ' data, ' . size($meta) . ' metadata, ' . size(max(0, $st['size'] - $data - $meta)) . ' other',
    ];
    if (($st['compressed_size'] ?? 0) > 0 && isset($st['uncompressed_size']))
        $rows['Compression'] = size($st['uncompressed_size']) . ' of blocks kept in ' . size($st['compressed_size'])
                             . ' (' . number_format($st['uncompressed_size'] / $st['compressed_size'], 2) . '&times;)';
    $rates = [];
    foreach (['demand_data' => 'data', 'demand_metadata' => 'metadata'] as $kind => $label)
        if (($r = arcHitRate($st, $kind)) !== null) $rates[] = number_format(100 * $r, 1) . "% $label";
    if ($rates) $rows['Hit rate since boot'] = implode(', ', $rates);
    return summaryTable($rows);
}

// The same for the L2ARC.
function l2Summary(): string {
    $st = arcStats();
    $size = $st['l2_size'] ?? 0;
    $asize = $st['l2_asize'] ?? 0;
    $rows = ['Holds' => size($size) . ' of blocks in ' . size($asize) . ' on the cache devices'
                        . ($asize > 0 ? ' (' . number_format($size / $asize, 2) . '&times;)' : ''),
             'Headers' => size($st['l2_hdr_size'] ?? 0) . ' of the ARC'];
    if (($r = arcHitRate($st, 'l2')) !== null) $rows['Hit rate since boot'] = number_format(100 * $r, 1) . '%';
    $rows['Errors since boot'] = number_format($st['l2_io_error'] ?? 0) . ' read, ' . number_format($st['l2_cksum_bad'] ?? 0) . ' checksum, '
                               . number_format($st['l2_writes_error'] ?? 0) . ' write';
    return summaryTable($rows);
}
