<?php
// ZFS Navigator: loads every shared include. Each page defines ZFSNAV, then requires this; the
// includes refuse to run (404) when requested on their own. Loading them runs no zfs command
// (only the settings redirect), so the cached-PNG fast path stays fast.
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

require __DIR__ . '/common.php';      // helpers, settings, sizes, bars
require __DIR__ . '/tables.php';      // the data-table style, propTable(), snapTable()
require __DIR__ . '/cylinder.php';    // the space cylinder and its PNG cache
require __DIR__ . '/space.php';       // space accounting and RAIDZ expansion
require __DIR__ . '/schedule.php';    // snapshot schedule and coverage charts
require __DIR__ . '/health.php';      // pool status, operations, disk info, bays
require __DIR__ . '/devices.php';     // the devices diagram
require __DIR__ . '/rrd.php';         // I/O history graphs
require __DIR__ . '/arc.php';         // the ARC (read cache) now
