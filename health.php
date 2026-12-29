<?php
// ZFS Navigator: the health of a pool (health.php?pool=NAME, the first pool without one):
// state, operations, the devices diagram and I/O history. ?every=N reloads it every N
// seconds, ?r=RANGE picks the graphs' range.

define('ZFSNAV', 1);
require __DIR__ . '/lib/all.php';
require __DIR__ . '/lib/data.php';

// The health page body.
function healthPage(string $pool): string {
    $m = poolModel($pool);
    if (!$m) return '<p>Could not read the status of ' . h($pool) . '.</p>';
    ['st' => $st, 'groups' => $groups] = $m;
    $msg = statusText($pool);
    $range = isset(RANGES[$_GET['r'] ?? '']) ? $_GET['r'] : 'day';
    $root = reset($st['vdevs']);
    $ok = $st['state'] === 'ONLINE' && !($st['error_count'] ?? 0);
    ob_start(); ?>
<?= BOX ?>>
  <tr><td bgcolor="<?= $ok ? '#c0ffc0' : '#ffc0c0' ?>">
    <font size="+1"><b><?= h($pool) ?> is <font color="<?= stateColour($st['state']) ?>"><?= h($st['state']) ?></font></b></font>
    &nbsp; <?= size($root['alloc_space'] ?? 0) ?> of <?= size($root['total_space'] ?? 0) ?> raw allocated.
    <?= isset($msg['errors']) ? 'Errors: ' . h($msg['errors']) : '' ?>
<?php foreach (['status' => 'Status', 'action' => 'Action', 'see' => 'See'] as $k => $t): if (isset($msg[$k])): ?>
    <p><b><?= $t ?>:</b> <?= nl2br(h($msg[$k])) ?></p>
<?php endif; endforeach; ?>
  </td></tr>
</table>

<?= sectionBar('Operations', 'operations', '#800000') ?>
<?php $ops = poolOperations($st);
    if (!$ops): ?>
<p><i>No scrub, resilver or other operation has run on this pool.</i></p>
<?php else: ?>
<?= TABLE ?>>
<?php foreach (array_values($ops) as $i => $op): ?>
  <tr bgcolor="<?= shade($i) ?>"><td valign="top" nowrap><b><?= $op['title'] ?></b></td>
    <td><?= $op['frac'] !== null ? progress($op['frac'], $op['seen']) . '<br>' : '' ?><?= implode('<br>', $op['lines']) ?></td></tr>
<?php endforeach; ?>
<?= TABLE_END ?>
<?php if (array_filter($ops, fn($o) => $o['seen'] !== null)): ?>
<p class="note">Dark: verified (blocks read and checked). Light: scanned, i.e. found and queued, in the order
   that keeps the disks reading sequentially.</p>
<?php endif; endif; ?>

<?= sectionBar('Devices', 'disk', '#800080') ?>
<?= devicesDiagram($pool, $m) ?>
<p class="note">The pool, then a branch for each class of vdev it has (data, and any special, dedup, log,
   cache or spare devices), then each vdev with its devices. Hover over a device for its full name.
   Each cylinder is one physical device, its height going by its size. The coloured part is
   its vdev's allocated share: ZFS spreads a vdev's data evenly over its disks, so they fill together.
   Green is online, orange online with errors, yellow degraded, red faulted or missing, grey offline.
   Errors are read/write/checksum since the last <tt>zpool clear</tt>; busy is the share of the last
   full minute the disk had I/O outstanding, marked red when the disk needs over 1.5&times; its vdev
   siblings' busy time per MiB moved: slower at the same work, it holds the others up. SMART data needs root, so it isn't shown here.</p>

<?= sectionBar('Performance', 'graphs', '#008080') ?>
<p>Range:
<?php foreach (RANGES as $r => $secs): ?>
  <?= $r === $range ? "<b>[$r]</b>" : '[<a href="' . h(url(array_merge($_GET, ['r' => $r]))) . "\">$r</a>]" ?>
<?php endforeach; ?></p>
<?php $leaves = array_merge(...array_map(fn($g) => $g['leaves'], $groups));
    $notes = [
        'Pool' => [POOL_GRAPHS, 'Averages of a 50-second <tt>zpool iostat</tt> sample taken each minute (it keeps no running
           totals, so the last 10 seconds of each minute go unseen). Bandwidth and operations count parity too.
           Disk latency is the time a request spent at the disk,
           not counting the time it queued in ZFS first (scrub and resilver reads queue on purpose).
           Gaps in it are times with no reads or writes to measure.
           Shaded bands, here and below, mark when a scrub, resilver or other pool operation was running.'],
        'Disks' => [DISK_GRAPHS, 'From each disk\'s running totals since boot (<tt>iostat -I</tt>), read every minute, so
           every second is counted. Bandwidth and operations are reads plus writes; average latency is service
           time per request over both, as the totals don\'t split it.
           Gaps in it are times with no reads or writes to measure.'],
    ];
    $shown = 0;
    foreach ($notes as $heading => [$list, $note]):
        $ok = array_filter(array_keys($list), fn($g) => graphArgs($pool, $g, RANGES[$range], $leaves) !== null);
        if (!$ok) continue;
        $shown++; ?>
<?= subHead($heading) ?>
<?php foreach ($ok as $g): ?>
<img src="<?= h(pageUrl('./', ['png' => 'rrd', 'pool' => $pool, 'g' => $g, 'r' => $range, 't' => intdiv(time(), 60)])) ?>" alt="<?= h(GRAPHS[$g]) ?>" align="top" hspace="4" vspace="4">
<?php endforeach; ?>
<br clear="all">
<?= note($note) ?>
<?php endforeach;
    if (!$shown): ?>
<p><i>No history yet: <tt>collect.php</tt> records it once a minute into <tt><?= RRD_DIR ?></tt>, run from
   cron (<tt>/usr/local/etc/cron.d/zfs-navigator</tt>, installed by the package). Is it there?</i></p>
<?php endif;
    return ob_get_clean();
}

$healthPool = $_GET['pool'] ?? '';
if ($healthPool === '') $healthPool = $poolNames[0] ?? '';
$view = in_array($healthPool, $poolNames, true) ? 'health' : 'missing';
$every = $view === 'health' && in_array((int)($_GET['every'] ?? 0), REFRESH, true) ? (int)($_GET['every'] ?? 0) : 0;
require __DIR__ . '/lib/header.php';

if ($view === 'health'): ?>
<?= sectionBar('Health of ' . h($healthPool), 'status', '#008080') ?>
<p>As of <?= date('H:i:s') ?>. Reload:
<?php foreach (REFRESH as $n): $label = $n ? 'every ' . ($n / 60) . ' min' : 'by hand'; ?>
  <?= $n === $every ? "<b>[$label]</b>" : '[<a href="' . h(url(['pool' => $healthPool] + ($n ? ['every' => $n] : []) + (isset($_GET['r']) ? ['r' => $_GET['r']] : []))) . "\">$label</a>]" ?>
<?php endforeach; ?></p>
<?= healthPage($healthPool) ?>

<?php else: ?>
<h2>Not found</h2>
<p>No such pool or dataset. <a href="./">Back to the overview</a>.</p>
<?php endif; ?>

<?php require __DIR__ . '/lib/footer.php';
