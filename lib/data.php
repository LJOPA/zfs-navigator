<?php
// ZFS Navigator: the data every page loads: pools, datasets, RAIDZ geometry and snapshots.
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

$pools = rows(ZPOOL, ['list', '-Hp', '-o', 'name,size,alloc,free,frag,cap,dedup,health']);
$poolNames = array_column($pools, 0);
$datasets = rows(ZFS, ['list', '-Hp', '-t', 'filesystem,volume', '-o',
    'name,type,used,avail,refer,usedbysnapshots,compressratio,mountpoint,written,quota,refquota']);
$dsNames = array_column($datasets, 0);
$GEO = [];
foreach ($datasets as $d) {
    if (!in_array($d[0], $poolNames, true)) continue;
    $GEO[$d[0]] = geometry($d[0], (float)$d[3], poolStatus($d[0]))
        ?? ['raw' => $d[2] + $d[3], 'rawFree' => (float)$d[3], 'old' => 1.0, 'free' => (float)$d[3],
            'zfsFree' => (float)$d[3], 'expanded' => []];
}

$snaps = rows(ZFS, ['list', '-Hp', '-t', 'snapshot', '-o', 'name,used,refer,creation,written,createtxg']);
$HELD = heldBySnapshot($snaps, $datasets);
