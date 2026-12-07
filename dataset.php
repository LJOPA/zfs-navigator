<?php
// ZFS Navigator: one dataset (dataset.php?ds=NAME): its children's cylinder, its snapshots
// and its properties.

define('ZFSNAV', 1);
require __DIR__ . '/lib/all.php';
require __DIR__ . '/lib/data.php';

$ds = $_GET['ds'] ?? '';
$view = in_array($ds, $dsNames, true) ? 'ds' : 'missing';
require __DIR__ . '/lib/header.php';

if ($view === 'ds'):
    $props = rows(ZFS, ['get', '-H', '-o', 'property,value,source', 'all', $ds]);
    $mine = array_filter($snaps, fn($s) => strstr($s[0], '@', true) === $ds); ?>
<h2>Dataset: <?= h($ds) ?></h2>
<?php if ($c = cylinder($ds, $datasets)): ?>
<?= $c ?>
<?= expansionNote(explode('/', $ds)[0]) ?>
<?php endif; ?>
<a name="snapshots"></a>
<h3>Snapshots (<?= count($mine) ?>)</h3>
<?php if ($mine):
    $dsRow = array_column($datasets, null, 0)[$ds]; ?>
<p><?= size($dsRow[5]) ?> in snapshots altogether.
   <b>Holds</b> is the old data a snapshot is the youngest to keep: what deleting it frees once every older
   snapshot has gone (they add up to the total). <b>Unique</b> is what deleting it alone would free now.<br>
   Filter: <input type="text" size="30" data-filter="snaps"></p>
<?= snapTable($mine) ?>
<?php else: ?>
<p><i>None.</i></p>
<?php endif; ?>
<?= propTable($props) ?>

<?php else: ?>
<h2>Not found</h2>
<p>No such pool or dataset. <a href="./">Back to the overview</a>.</p>
<?php endif; ?>

<?php require __DIR__ . '/lib/footer.php';
