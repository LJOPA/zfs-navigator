<?php
// ZFS Navigator: one pool (pool.php?pool=NAME): `zpool status` and its properties.

define('ZFSNAV', 1);
require __DIR__ . '/lib/all.php';
require __DIR__ . '/lib/data.php';

$pool = $_GET['pool'] ?? '';
$view = in_array($pool, $poolNames, true) ? 'pool' : 'missing';
require __DIR__ . '/lib/header.php';

if ($view === 'pool'):
    [, $status] = run(ZPOOL, ['status', '-v', $pool]);
    $props = rows(ZPOOL, ['get', '-H', '-o', 'property,value,source', 'all', $pool]); ?>
<h2>Pool: <?= h($pool) ?></h2>
<?= BOX ?>><tr><td><pre><?= h(implode("\n", $status)) ?></pre></td></tr></table>
<?= propTable($props) ?>

<?php else: ?>
<h2>Not found</h2>
<p>No such pool or dataset. <a href="./">Back to the overview</a>.</p>
<?php endif; ?>

<?php require __DIR__ . '/lib/footer.php';
