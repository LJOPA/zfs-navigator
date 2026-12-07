<?php
// ZFS Navigator: the top of every page: head, top bar and sidebar, up to the page's own content.
// The page sets $view ('home', 'ds', 'pool', 'health', 'schedule' or 'missing'), and for the
// health page $healthPool and $every (its refresh interval).
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

$every = $every ?? 0;
$host = php_uname('n');
?><!doctype html>
<html>
<head>
<meta charset="utf-8">
<title>ZFS Navigator: <?= h($host) ?></title>
<?php if ($every): ?><meta http-equiv="refresh" content="<?= $every ?>"><?php endif; ?>
<style>th[data-sort] { cursor: pointer; }</style>
</head>
<body bgcolor="#c0c0c0" text="#000000" link="#0000ee" vlink="#551a8b">
<?php // Top navigation: one bar across the page, the current page in bold without a link.
$nav = ['home' => ['Pools &amp; Datasets', './']];
foreach ($poolNames as $pn) $nav["health:$pn"] = ['Health of ' . h($pn), pageUrl('health.php', ['pool' => $pn])];
$nav['schedule'] = ['Snapshot schedule', pageUrl('schedule.php')];
$here = $view === 'health' ? "health:$healthPool" : $view;
$items = [];
foreach ($nav as $v => [$label, $href])
    $items[] = $here === $v ? "<font color=\"#ffff00\"><b>$label</b></font>"
                            : '<a href="' . h($href) . "\"><font color=\"#ffffff\"><b>$label</b></font></a>";
?>
<table width="100%" border="0" cellspacing="0" cellpadding="6" bgcolor="#000080"><tr><td>
  <font color="#ffffff"><?= implode(' &nbsp;|&nbsp; ', $items) ?></font>
</td></tr></table>
<table width="100%" border="0" cellspacing="0" cellpadding="10"><tr>
<?php if (setting('sidebar') === 'closed'): ?>
<td width="16" valign="top" bgcolor="#a8a8a8">
  <a href="<?= h(url(array_merge($_GET, ['sidebar' => 'open']))) ?>" title="Show the sidebar"><b>&raquo;</b></a>
</td>
<?php else: ?>
<td width="170" valign="top" bgcolor="#a8a8a8" nowrap>
  <div align="right"><small><a href="<?= h(url(array_merge($_GET, ['sidebar' => 'closed']))) ?>" title="Hide the sidebar">&laquo; Hide</a></small></div>
  <form method="get">
<?php foreach ($_GET as $k => $v): if (is_string($v)): ?>
    <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
<?php endif; endforeach; ?>
<?php foreach (['units' => ['Units', ['1024' => 'Binary (KiB, MiB, GiB)', '1000' => 'Decimal (kB, MB, GB)']],
                'scale' => ['Cylinder scale', ['linear' => 'Linear', 'log' => 'Logarithmic']],
                'bands' => ['Snapshot groups', ['freq' => 'By frequency', 'age' => 'By age']]] as $name => [$title, $choices]): ?>
    <b><?= $title ?></b><br>
<?php foreach ($choices as $value => $label): ?>
    <input type="radio" name="<?= $name ?>" id="<?= "$name-$value" ?>" value="<?= $value ?>"<?= setting($name) === (string)$value ? ' checked' : '' ?> onclick="this.form.submit()">
    <label for="<?= "$name-$value" ?>"><?= $label ?></label><br>
<?php endforeach; ?>
    <br>
<?php endforeach; ?>
    <noscript><input type="submit" value="Set"></noscript>
  </form>
</td>
<?php endif; ?>
<td valign="top">
<h1>ZFS Navigator <small>on <?= h($host) ?></small></h1>
<hr>

