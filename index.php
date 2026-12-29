<?php
// ZFS Navigator, a read-only ZFS browser: pools, datasets, properties and snapshots.
// Only runs `zpool list/status/get` and `zfs list/get`; never changes anything.
//
// This is the home page (Pools & Datasets), and it answers every ?png= picture: the space
// cylinders, the devices diagram, the snapshot coverage charts and the RRD graphs. The other
// pages are dataset.php, pool.php, health.php and schedule.php; the shared code is in lib/.

define('ZFSNAV', 1);
require __DIR__ . '/lib/all.php';

// The pages used to be views of this file: send old bookmarks (?ds=, ?pool=, ?health=,
// ?schedule) to their own pages, with the rest of the query kept.
if (!isset($_GET['png'])) {
    $q = $_GET;
    $to = null;
    if (isset($q['health'])) { $to = 'health.php'; $q = ['pool' => $q['health']] + array_diff_key($q, ['health' => 1, 'pool' => 1]); }
    elseif (isset($q['schedule'])) { $to = 'schedule.php'; unset($q['schedule']); }
    elseif (isset($q['pool'])) $to = 'pool.php';
    elseif (isset($q['ds'])) $to = 'dataset.php';
    if ($to) {
        header('Location: ' . pageUrl($to, $q), true, 301);
        exit;
    }
}

// ?png=...&v=KEY with KEY already in the PNG cache: served before any zfs command runs.
if (isset($_GET['png']) && preg_match('/^[0-9a-f]{32}$/', $_GET['v'] ?? '')
        && is_file($f = CACHE_DIR . "/{$_GET['v']}.png")) {
    @touch($f);                                    // keep it from being swept while in use
    sendPng($f, true);
    exit;
}

// ?png=rrd&pool=POOL&g=GRAPH&r=RANGE&w=WIDTH: an I/O history graph for the health page, drawn by
// rrdtool with a plot WIDTH pixels wide (the page's script picks it to fit the window).
if (($_GET['png'] ?? '') === 'rrd') {
    $p = $_GET['pool'] ?? '';
    $st = in_array($p, array_column(rows(ZPOOL, ['list', '-H', '-o', 'name']), 0), true) ? poolStatus($p) : null;
    $w = $_GET['w'] ?? '';
    $w = isDigits($w) ? max(PLOT_MIN, min(PLOT_MAX, (int)$w)) : PLOT_MAX;
    $args = $st && isset(GRAPHS[$_GET['g'] ?? ''], RANGES[$_GET['r'] ?? ''])
        ? graphArgs($p, $_GET['g'], RANGES[$_GET['r']], array_merge(...array_map(fn($g) => $g['leaves'], annotateLeaves(vdevGroups($st)))), $w)
        : null;
    $png = $args ? shell_exec(RRDTOOL . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>/dev/null') : null;
    if (!$png || !str_starts_with($png, "\x89PNG")) { http_response_code(404); exit; }
    header('Content-Type: image/png');
    header('Cache-Control: max-age=60');            // a new sample arrives once a minute
    echo $png;
    exit;
}

// ?png=devices&pool=POOL&t=MINUTE: the health page's devices diagram. It shows each disk's
// busy %, which changes every minute, so it is drawn on each request rather than cached on disk.
if (($_GET['png'] ?? '') === 'devices') {
    $p = $_GET['pool'] ?? '';
    $m = in_array($p, array_column(rows(ZPOOL, ['list', '-H', '-o', 'name']), 0), true) ? poolModel($p) : null;
    if (!$m || !function_exists('imagepng')) { http_response_code(404); exit; }
    header('Content-Type: image/png');
    header('Cache-Control: max-age=60');            // a new sample arrives once a minute
    imagepng(devicesImage(devicesLayout($p, $m)));
    exit;
}

require __DIR__ . '/lib/data.php';

// ?png=coverage&of=DATASET: what each of its snapshots captured (moves with the clock, so not cached).
if (($_GET['png'] ?? '') === 'coverage') {
    $c = in_array($_GET['of'] ?? '', $dsNames, true) ? coverageLayout($_GET['of'], $snaps, $datasets) : null;
    if (!$c || !function_exists('imagepng')) { http_response_code(404); exit; }
    header('Content-Type: image/png');
    header('Cache-Control: no-cache');
    imagepng(coverageImage($c));
    exit;
}

// ?png=1&of=DATASET&v=KEY: the cylinder image for the page's <img>, not cached yet (or the
// data changed since the page was drawn: then the current picture, not to be kept by the browser).
if (isset($_GET['png'])) {
    $c = in_array($_GET['of'] ?? '', $dsNames, true) ? cylinderLayout($_GET['of'], $datasets) : null;
    if (!$c || !function_exists('imagepng')) { http_response_code(404); exit; }
    $key = cylinderKey($c);
    $file = CACHE_DIR . "/$key.png";
    if (!is_file($file)) {
        $tmp = CACHE_DIR . "/.$key." . getmypid();
        if (is_dir(CACHE_DIR) && is_writable(CACHE_DIR) && imagepng(cylinderImage($c), $tmp) && rename($tmp, $file)) {
            sweepCache();
        } else {
            @unlink($tmp);                         // no usable cache: just draw it
            header('Content-Type: image/png');
            header('Cache-Control: no-cache');
            imagepng(cylinderImage($c));
            exit;
        }
    }
    sendPng($file, ($_GET['v'] ?? '') === $key);
    exit;
}


$snapCount = [];
foreach ($snaps as $s) {
    $ds = strstr($s[0], '@', true);
    $snapCount[$ds] = ($snapCount[$ds] ?? 0) + 1;
}

$view = 'home';
require __DIR__ . '/lib/header.php';
?>
<?php foreach ($poolNames as $name): if ($c = cylinder($name, $datasets)): ?>
<?= sectionBar('Space in ' . h($name), 'disk', '#008080') ?>
<?= $c ?>
<?php endif; endforeach; ?>

<?= sectionBar('Pools', 'pools', '#800000') ?>
<?= TABLE ?>>
  <tr bgcolor="#d4d0c8"><th>Pool</th><th>Health</th><th>Raw size</th><th>Raw allocated</th><th>Raw free</th><th>Free for data</th><th>Capacity</th><th>Frag</th><th>Dedup</th></tr>
<?php foreach (array_values($pools) as $i => [$name, $sz, $alloc, $free, $frag, $cap, $dedup, $health]): ?>
  <tr bgcolor="<?= shade($i) ?>">
    <td nowrap><?= icon('root16') ?>&nbsp;<b><a href="<?= pageUrl('pool.php', ['pool' => $name]) ?>"><?= h($name) ?></a></b></td>
    <td nowrap><?= $health === 'ONLINE' ? icon('ok16') . '&nbsp;' : '' ?><a href="<?= h(pageUrl('health.php', ['pool' => $name])) ?>"><font color="<?= $health === 'ONLINE' ? '#008000' : '#ff0000' ?>"><b><?= h($health) ?></b></font></a></td>
    <td align="right"><tt><?= size($sz) ?></tt></td>
    <td align="right"><tt><?= size($alloc) ?></tt></td>
    <td align="right"><tt><?= size($free) ?></tt></td>
    <td align="right"><tt><?= isset($GEO[$name]) ? size($GEO[$name]['free']) : '-' ?></tt></td>
    <td nowrap><?= bar((float)$alloc, (float)$sz) ?> <tt><?= h($cap) ?>%</tt></td>
    <td align="right"><tt><?= h($frag) ?>%</tt></td>
    <td align="right"><tt><?= h($dedup) ?>x</tt></td>
  </tr>
<?php endforeach; ?>
<?= TABLE_END ?>
<?= note("Raw figures include parity. Free for data is what new writes can use, after parity and ZFS's reserved slop space.") ?>
<?php foreach ($poolNames as $name) echo expansionNote($name); ?>


<?= sectionBar('Datasets (' . count($datasets) . ')', 'folder', '#800080') ?>
<?= TABLE ?> class="sortable">
  <thead><tr bgcolor="#d4d0c8">
    <th data-sort="s">Name</th><th data-sort="n">Used</th><th data-sort="n">Share of pool</th>
    <th data-sort="n">Free</th><th data-sort="n">Refer</th><th data-sort="n">Snap space</th><th data-sort="n">Snaps</th>
    <th data-sort="n">Ratio</th><th data-sort="s">Mountpoint</th>
  </tr></thead>
  <tbody>
<?php foreach (array_values($datasets) as $i => [$name, $type, $used, $avail, $refer, $usnap, $ratio, $mnt]):
    $depth = substr_count($name, '/');
    $raw = rawBytes($name, (float)$used);
    $poolRaw = geo($name)['raw'];
    $pct = $poolRaw > 0 ? 100 * $raw / $poolRaw : 0;
    $realFree = realFree($name, (float)$avail);
    $n = $snapCount[$name] ?? 0; ?>
  <tr bgcolor="<?= shade($i) ?>">
    <?= td(str_repeat('&nbsp;&nbsp;&nbsp;&nbsp;', $depth)
           . icon($depth === 0 ? 'root16' : ($type === 'volume' ? 'volume16' : 'fs16')) . '&nbsp;<a href="' . pageUrl('dataset.php', ['ds' => $name]) . '">' . h($name) . '</a>'
           . ($type === 'volume' ? ' <i>(volume)</i>' : ''), $name) ?>
    <?= td('<tt>' . size($used) . '</tt>', $used, 'right') ?>
    <?= td(bar($raw, $poolRaw, 80) . '<tt>' . number_format($pct, 1) . '%</tt>', $pct) ?>
    <?= td('<tt>' . size($realFree) . '</tt>', $realFree, 'right') ?>
    <?= td('<tt>' . size($refer) . '</tt>', $refer, 'right') ?>
    <?= td('<tt>' . size($usnap) . '</tt>', $usnap, 'right') ?>
    <?= td($n ? '<a href="' . pageUrl('dataset.php', ['ds' => $name]) . "#snapshots\">$n</a>" : '0', $n, 'right') ?>
    <?= td('<tt>' . h($ratio) . 'x</tt>', $ratio, 'right') ?>
    <?= td('<tt>' . h($mnt) . '</tt>', $mnt) ?>
  </tr>
<?php endforeach; ?>
  </tbody>
<?= TABLE_END ?>

<?php require __DIR__ . '/lib/footer.php';
