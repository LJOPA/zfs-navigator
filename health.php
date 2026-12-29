<?php
// ZFS Navigator: the health of a pool (health.php?pool=NAME, the first pool without one):
// state, operations, the devices diagram and I/O history. ?every=N reloads it every N
// seconds, ?r=RANGE picks the graphs' range.

define('ZFSNAV', 1);
require __DIR__ . '/lib/all.php';
require __DIR__ . '/lib/data.php';

// The health page body.
function healthPage(string $pool): string {
    global $BASE;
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
<div id="charts"></div>
<script type="text/javascript">
<!--
// Charts are drawn to fit two across, down to a plot of 480 pixels; in a narrower window there is
// one to a row. chart() writes each picture at the right size as the page loads, so none is drawn
// twice; fitCharts() asks for new ones when the window or the sidebar changes. ES3, as in footer.php.
function plotWidth() {
  var box = document.getElementById('charts'), left = 0, el, win, room, w;
  for (el = box; el; el = el.offsetParent) left += el.offsetLeft;
  // Always leave room for a scroll bar, which may only appear once the charts are in.
  win = Math.min(document.documentElement.clientWidth, (window.innerWidth || 9999) - 16);
  room = Math.min(box.offsetWidth, win - left - 10);
  // Around the plot: 95 pixels of axis and frame, 8 of margin and the space between pictures.
  w = Math.floor(room / 2) - 108;
  if (w < 480) w = room - 108;
  w = Math.floor(w / 10) * 10;
  return w > 0 ? Math.max(<?= PLOT_MIN ?>, Math.min(<?= PLOT_MAX ?>, w)) : <?= PLOT_MAX ?>;
}
var plot = plotWidth(), fitTimer = null;
function chart(src, alt) {
  document.write('<img name="chart" src="' + src + '&amp;w=' + plot + '" alt="' + alt + '" align="top" hspace="4" vspace="4">');
}
function fitCharts() {
  var w = plotWidth(), i, img;
  if (w == plot) return;
  plot = w;
  for (i = 0; i < document.images.length; i++) {
    img = document.images[i];
    if (img.name == 'chart') img.src = img.src.replace(/&w=\d+/, '&w=' + w);
  }
}
window.onresize = function () {
  if (fitTimer) clearTimeout(fitTimer);
  fitTimer = setTimeout(fitCharts, 300);
};
// -->
</script>
<?php $leaves = array_merge(...array_map(fn($g) => $g['leaves'], $groups));
    $notes = [
        'Pool' => [POOL_GRAPHS, 'Averages of a 50-second <tt>zpool iostat</tt> sample taken each minute (it keeps no running
           totals, so the last 10 seconds of each minute go unseen). Bandwidth and operations count parity too.
           Disk latency is the time a request spent at the disk,
           not counting the time it queued in ZFS first (scrub and resilver reads queue on purpose).
           Gaps in it are times with no reads or writes to measure.
           Shaded bands, here and below, mark when a scrub, resilver or other pool operation was running.'],
        'ARC' => [ARC_GRAPHS, 'The ARC is ZFS\'s read cache in memory. There is one for the whole system, shared by every pool.
           Its hits and misses are running totals since boot, read every minute, so every second is counted.
           Hit rate and requests count only what something asked for: a hit was answered from memory, a miss
           from disk, and one in flight was already on its way from disk. A gap in the hit rate is a time with no requests.
           Prefetch misses are blocks ZFS read ahead because it expected them to be wanted, so they aren\'t a bad sign.
           ZFS moves the target below the maximum when other programs need the memory.
           The Size bar stands for all of the system\'s RAM, in the same colours as the size graph; dark grey is the room the ARC may still
           grow into, light grey the rest of the RAM. Other is the ARC\'s own bookkeeping, such as headers and its records of files.
           The Breakdown bar stands for the ARC alone, in the parts htop shows. Most frequently used (its MFU) is blocks asked for
           more than once, most recently used (MRU) those asked for once lately. Anonymous (Anon) is blocks not yet tied to a place
           on disk, mostly new data waiting to be written. Those three are the data and metadata. Headers (Hdr) are the index of what
           is cached, and Other (Oth) is ZFS\'s records of files and the buffers in use; together they are the Size bar\'s Other.'],
        'L2ARC' => [L2_GRAPHS, 'The L2ARC is the ARC\'s second level, on the cache devices of every pool together. Only reads the ARC
           missed are looked up in it, prefetches included, so its hit rate is naturally much lower than the ARC\'s. ZFS fills
           it slowly with blocks about to leave the ARC. Finding them again takes some of the ARC\'s memory, shown as headers.'],
        'Disks' => [DISK_GRAPHS, 'From each disk\'s running totals since boot (<tt>iostat -I</tt>), read every minute, so
           every second is counted. Bandwidth and operations are reads plus writes; average latency is service
           time per request over both, as the totals don\'t split it.
           Gaps in it are times with no reads or writes to measure.'],
    ];
    $shown = 0;
    foreach ($notes as $heading => [$list, $note]):
        $ok = array_filter(array_keys($list), fn($g) => graphArgs($pool, $g, RANGES[$range], $leaves) !== null);
        if ($heading === 'L2ARC' && !hasL2(arcStats())) continue;
        $summary = match ($heading) { 'ARC' => arcSummary(), 'L2ARC' => l2Summary(), default => '' };
        if (!$ok && $summary === '') continue;
        if ($ok) $shown++; ?>
<?= subHead($heading) ?>
<?= $summary ?>
<?php foreach ($ok as $g):
        // u: unread, but browsers keep pictures for a minute, and changing the units must get new ones
        $src = h(pageUrl('./', ['png' => 'rrd', 'pool' => $pool, 'g' => $g, 'r' => $range, 'u' => $BASE, 't' => intdiv(time(), 60)])); ?>
<script type="text/javascript">chart('<?= $src ?>', '<?= h(GRAPHS[$g]) ?>');</script>
<noscript><img src="<?= $src ?>" alt="<?= h(GRAPHS[$g]) ?>" align="top" hspace="4" vspace="4"></noscript>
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
