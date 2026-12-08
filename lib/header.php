<?php
// ZFS Navigator: the top of every page: head, banner, sidebar and navigation buttons, up to
// the page's own content.
// The page sets $view ('home', 'ds', 'pool', 'health', 'schedule' or 'missing'), and for the
// health page $healthPool and $every (its refresh interval).
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

$every = $every ?? 0;
$host = gethostname();
// The full name, as collect.php last looked it up: pages never wait on DNS themselves.
$full = @file_get_contents(RRD_DIR . '/hostname');
if (!str_contains($host, '.') && is_string($full) && str_starts_with(trim($full), "$host.")) $host = trim($full);
?><!doctype html>
<html>
<head>
<meta charset="utf-8">
<title>ZFS Navigator: <?= h($host) ?></title>
<?php if ($every): ?><meta http-equiv="refresh" content="<?= $every ?>"><?php endif; ?>
<style>
body, td, th { font-family: "MS Sans Serif", "Microsoft Sans Serif", Geneva, Arial, sans-serif; font-size: 13px; }
th[data-sort] { cursor: pointer; }
img.nav { display: block; }
#fold { position: fixed; left: 8px; bottom: 0; }
table.bar { margin: 20px 0 10px; }
p.note { max-width: 720px; }
</style>
</head>
<body bgcolor="#cccccc" background="img/paper.png" text="#000000" link="#0000ee" vlink="#551a8b">
<?php // Both states are on the page, one of them hidden: the links reload it with ?sidebar=,
// but where JavaScript runs, fold() (footer.php) swaps them in place and sets the cookie itself.
// "Hide" is in the settings' tab; the link that brings the sidebar back stays at the bottom of
// the window.
$closed = setting('sidebar') === 'closed';
$hidden = fn(bool $hide) => $hide ? ' style="display: none"' : ''; ?>
<div id="fold"><table id="fold-show" width="24" border="0" cellspacing="0" cellpadding="6" bgcolor="#cccccc" background="img/paper.png"<?= $hidden(!$closed) ?>><tr><td align="center">
<a href="<?= h(url(array_merge($_GET, ['sidebar' => 'open']))) ?>" onclick="return fold(false)" title="Show the sidebar"><font color="#600020"><b>&raquo;</b></font></a>
</td></tr></table></div>
<table width="100%" border="0" cellspacing="0" cellpadding="8" bgcolor="#600020" background="img/banner.png"><tr>
<td height="72" nowrap><font color="#ffffff" size="6" face="Arial Black, Arial, Helvetica"><b><i>ZFS Navigator</i></b></font><br>
<font color="#ffff00"><b>on <?= h($host) ?></b></font></td>
</tr></table>
<table width="100%" border="0" cellspacing="0" cellpadding="0"><tr><td height="10"></td></tr></table>
<table width="100%" border="0" cellspacing="0" cellpadding="0"><tr>
<td id="strip" width="24"<?= $hidden(!$closed) ?>><table width="24" border="0" cellspacing="0" cellpadding="0"><tr><td>&nbsp;</td></tr></table></td>
<td id="side" width="204" valign="top" nowrap<?= $hidden($closed) ?>>
<table width="204" border="0" cellspacing="0" cellpadding="0">
<?php // Navigation: an index tab per page in its own colour, a photo fading into it and its name
// drawn on it (art/make.py), as wide as the sidebar. The open one (the current page; the
// dataset and pool pages count as Pools & Datasets) is pressed in, and a strip of its colour
// (img/NAME-band.png) fades out rightwards down the page's edge. Then the display settings
// and "Hide" (which folds the whole sidebar away), in a grey tab that is always pressed in.
$nav = ['home' => ['platter', 'Pools &amp; Datasets', './', '']];
foreach ($poolNames as $pn)                    // with several pools, each button says which
    $nav["health:$pn"] = ['dashboard', 'Performance &amp; Health' . (count($poolNames) > 1 ? ': ' . h($pn) : ''),
                          pageUrl('health.php', ['pool' => $pn]), count($poolNames) > 1 ? h($pn) : ''];
$nav['schedule'] = ['clock', 'Snapshot schedule', pageUrl('schedule.php'), ''];
$here = match ($view) { 'health' => "health:$healthPool", 'ds', 'pool' => 'home', default => $view };
$band = isset($nav[$here]) ? $nav[$here][0] : '';  // no tab open (a missing page): no strip
// The open tab's edges curve out into its strip round the corners of the tabs above and below
// (with no caption between): those show a corner of its colour behind their rounded corner.
// Above the first tab is a cap, curved when that tab is open; below the last, the settings' tab.
$keys = array_keys($nav);
$at = array_search($here, $keys, true);
$behind = [];
if ($at !== false && $at > 0 && $nav[$keys[$at - 1]][3] === '') $behind[$keys[$at - 1]] = "$band-above";
if ($at !== false && $nav[$here][3] === '') $behind[$keys[$at + 1] ?? 'settings'] = "$band-below";
$cap = 'img/' . ($at === 0 ? "$band-cap" : 'cap'); ?>
  <tr><td><img src="<?= $cap ?>.png" srcset="<?= $cap ?>-2x.png 2x" width="204" height="10" border="0" class="nav" alt=""></td></tr>
<?php foreach ($nav as $v => [$pic, $label, $href, $caption]):
    $open = $here === $v;
    $file = 'img/' . $pic . ($open ? '-on' : '');      // and a double-size copy for sharp screens
    $face = "<img src=\"$file.png\" srcset=\"$file-2x.png 2x\" width=\"204\" height=\"76\" border=\"0\" class=\"nav\" alt=\"$label\">";
    if (!$open || $view === 'ds' || $view === 'pool') $face = '<a href="' . h($href) . "\">$face</a>"; ?>
  <tr><td<?= isset($behind[$v]) ? " background=\"img/{$behind[$v]}.png\"" : '' ?>><?= $face ?></td></tr>
<?php if ($caption !== ''): ?>  <tr><td align="center"><b><?= $caption ?></b></td></tr>
<?php endif; ?>
<?php endforeach; ?>
  <tr><td<?= isset($behind['settings']) ? " background=\"img/{$behind['settings']}.png\"" : '' ?>><img src="img/settings-top.png" srcset="img/settings-top-2x.png 2x" width="204" height="14" border="0" class="nav" alt=""></td></tr>
  <tr><td background="img/settings-side.png"><table border="0" cellspacing="0" cellpadding="0"><tr><td width="12"></td><td>
  <form method="get">
<?php foreach ($_GET as $k => $v): if (is_string($v)): ?>
    <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
<?php endif; endforeach; ?>
<?php foreach (['units' => ['ruler', 'Units', ['1024' => 'Binary (KiB, MiB, GiB)', '1000' => 'Decimal (kB, MB, GB)']],
                'scale' => ['bars', 'Cylinder scale', ['linear' => 'Linear', 'log' => 'Logarithmic']],
                'bands' => ['camera', 'Snapshot groups', ['freq' => 'By frequency', 'age' => 'By age']]] as $name => [$pic, $title, $choices]): ?>
    <table border="0" cellspacing="0" cellpadding="0"><tr><td width="24" align="center" valign="middle"><?= icon($pic . '16', 20) ?></td>
      <td valign="middle">&nbsp;<font color="#600020"><b><?= $title ?></b></font></td></tr></table>
<?php foreach ($choices as $value => $label): ?>
    <input type="radio" name="<?= $name ?>" id="<?= "$name-$value" ?>" value="<?= $value ?>"<?= setting($name) === (string)$value ? ' checked' : '' ?> onclick="this.form.submit()">
    <label for="<?= "$name-$value" ?>"><?= $label ?></label><br>
<?php endforeach; ?>
    <br>
<?php endforeach; ?>
    <noscript><input type="submit" value="Set"></noscript>
  </form>
  <div align="right"><a href="<?= h(url(array_merge($_GET, ['sidebar' => 'closed']))) ?>" onclick="return fold(true)" title="Hide the sidebar"><font color="#600020"><b>&laquo; Hide</b></font></a></div>
  </td><td width="14"></td></tr></table></td></tr>
  <tr><td><img src="img/settings-bottom.png" srcset="img/settings-bottom-2x.png 2x" width="204" height="14" border="0" class="nav" alt=""></td></tr>
</table>
</td>
<td id="band" width="32"<?= $band !== '' ? " background=\"img/$band-band.png\"" : '' ?><?= $hidden($closed) ?>><table width="32" border="0" cellspacing="0" cellpadding="0"><tr><td></td></tr></table></td>
<td valign="top"><table width="100%" border="0" cellspacing="0" cellpadding="10"><tr><td>
