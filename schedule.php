<?php
// ZFS Navigator: the snapshot schedule (schedule.php): zfstools' cron jobs, what each
// dataset's snapshots captured, and the snapshots coming up.

define('ZFSNAV', 1);
require __DIR__ . '/lib/all.php';
require __DIR__ . '/lib/data.php';

$view = 'schedule';
require __DIR__ . '/lib/header.php';

    $model = scheduleModel($datasets, $snaps);
    $sched = $model['sched'];
    $used = array_column($snaps, 1, 0); ?>
<?= sectionBar('Snapshot schedule', 'schedule', '#008080') ?>
<?php if (!$sched): ?>
<p><i>No zfs-auto-snapshot (zfstools) jobs found in <?= h(implode(', ', CRON_FILES)) ?>.</i></p>
<?php else: ?>
<p>From zfstools' cron jobs in <tt><?= h(implode(', ', array_unique(array_column($sched, 'file')))) ?></tt>.
   Times are <?= date('T') ?>. Datasets opt in with <tt>com.sun:auto-snapshot</tt>
   (or <tt>com.sun:auto-snapshot:<i>interval</i></tt> for one interval).
<?php if (!array_filter(array_column($sched, 'keepEmpty'))): ?>
   Each run also deletes that interval's snapshots that took no space (zfstools does unless run with <tt>-k</tt>),
   so there are often fewer than the number kept, reaching further back.
<?php endif; ?></p>
<?= TABLE ?>>
  <tr bgcolor="#d4d0c8"><th>Interval</th><th>Runs</th><th>Keeps</th><th>Reaches back</th><th>Next run</th><th>Datasets (snapshots now)</th></tr>
<?php foreach (array_values($sched) as $i => $s):
    $on = [];
    foreach ($model['lanes'] as $dsn => $lanes)
        foreach ($lanes as $l)
            if ($l['sched'] === $s && $l['on'])
                $on[] = dsIcon($dsn) . '&nbsp;<a href="' . h(pageUrl('dataset.php', ['ds' => $dsn]) . '#snapshots') . '">' . h($dsn) . '</a> (' . count($l['snaps']) . ')'; ?>
  <tr bgcolor="<?= shade($i) ?>">
    <td><b><?= h($s['interval']) ?></b><?= $s['pool'] ? ' <i>(' . h($s['pool']) . ' only)</i>' : '' ?></td>
    <td><?= h(cronText($s['fields'])) ?></td>
    <td align="right"><?= $s['keep'] ?></td>
    <td><?= $s['reach'] ? 'about ' . spanText($s['reach']) : '-' ?></td>
    <td nowrap><tt><?= $s['next'] ? date('D Y-m-d H:i', $s['next']) : '-' ?></tt></td>
    <td nowrap><?= $on ? implode('<br>', $on) : '<i>none</i>' ?></td>
  </tr>
<?php endforeach; ?>
<?= TABLE_END ?>

<?= sectionBar('What each snapshot captured', 'snapshots', '#800000') ?>
<p class="note">One chart per dataset, newest at the top. A snapshot holds the changes made between the
   previous snapshot (of any interval) and itself, so each bar runs from the one to the other and the
   black tick is when it was taken; restoring it gets you the dataset as it was at that tick. Beside each
   bar: how long a window that is, and how much data was written in it. Bars are shaded by the schedule
   that took the snapshot: the more often it runs, the lighter. The hollow bar at the top is
   changes since the newest snapshot, not captured yet. An hourly window longer than an hour means the
   snapshots in between took no space and zfstools deleted them.</p>
<?php foreach (array_column($datasets, 0) as $dsn): if ($c = coverage($dsn, $snaps, $datasets)): ?>
<?= subHead(dsIcon($dsn) . '&nbsp;<a href="' . h(pageUrl('dataset.php', ['ds' => $dsn]) . '#snapshots') . '">' . h($dsn) . '</a>') ?>
<?= $c ?>
<?php endif; endforeach; ?>

<?= sectionBar('Coming up', 'upcoming', '#800080') ?>
<?php
    $next = [];
    foreach ($sched as $s) if ($s['next']) $next[] = $s;
    usort($next, fn($a, $b) => $a['next'] <=> $b['next']); ?>
<?= TABLE ?>>
  <tr bgcolor="#d4d0c8"><th>When</th><th>Interval</th><th>Dataset</th><th>Likely outcome</th></tr>
<?php $i = 0;
    foreach ($next as $s):
    foreach ($model['lanes'] as $dsn => $lanes):
        foreach ($lanes as $l):
            if ($l['sched'] !== $s || !$l['on']) continue;
            // zfstools: take the new snapshot, delete the others of this interval that took no
            // space, then keep the newest KEEP.
            $empty = array_values(array_filter($l['snaps'], fn($sn) => (float)($used[$sn['name']] ?? 1) == 0));
            $kept = array_values(array_filter($l['snaps'], fn($sn) => (float)($used[$sn['name']] ?? 1) != 0));
            $expire = array_slice($kept, max(0, $s['keep'] - 1));
            $what = ['new snapshot'];
            if ($empty) $what[] = count($empty) . ' empty one' . (count($empty) > 1 ? 's' : '') . ' deleted';
            if ($expire) $what[] = 'expires ' . implode(', ', array_map(fn($sn) => '<tt>' . h(explode('@', $sn['name'], 2)[1]) . '</tt>', $expire));
            else $what[] = 'nothing expires (' . (count($kept) + 1) . ' of ' . $s['keep'] . ')'; ?>
  <tr bgcolor="<?= shade($i++) ?>">
    <td nowrap><tt><?= date('D H:i', $s['next']) ?></tt></td>
    <td><?= h($s['interval']) ?></td>
    <td nowrap><?= dsIcon($dsn) ?>&nbsp;<a href="<?= h(pageUrl('dataset.php', ['ds' => $dsn]) . '#snapshots') ?>"><?= h($dsn) ?></a></td>
    <td><?= implode('; ', $what) ?></td>
  </tr>
<?php endforeach; endforeach; endforeach; ?>
<?= TABLE_END ?>
<?php endif; ?>

<?php require __DIR__ . '/lib/footer.php';
