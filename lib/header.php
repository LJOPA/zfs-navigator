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
#fold { position: fixed; left: 8px; bottom: 24px; }
#banner { background-image: image-set("<?= img('banner.png') ?>" 1x, "<?= img('banner-2x.png') ?>" 2x); }
#side, #strip { height: calc(100vh - 114px); background-position: right top; background-image: image-set("<?= img('edge.png') ?>" 1x, "<?= img('edge-2x.png') ?>" 2x); }
#settings-side { background-image: image-set("<?= img('settings-side.png') ?>" 1x, "<?= img('settings-side-2x.png') ?>" 2x); }
#settings { position: sticky; top: calc(100vh - 304px); }
#band, #page { border: solid #201010; border-width: 1px 0; }
#band { background-repeat: repeat-y, repeat; }
#page { border-right-width: 1px; border-radius: 0 14px 14px 0; background-position: -32px 0; }
table.bar { margin: 20px 0 10px; }
p.note { max-width: 720px; }
</style>
</head>
<body bgcolor="#808080" text="#000000" link="#0000ee" vlink="#551a8b">
<?php // Both states are on the page, one of them hidden: the links reload it with ?sidebar=,
// but where JavaScript runs, fold() (footer.php) swaps them in place and sets the cookie itself.
// "Hide" is a tab of its own below the settings; with the sidebar hidden it shrinks to a small
// one in the same corner of the window, which brings the sidebar back. It looks pressed in while
// the sidebar is open and raised while it is hidden. The page's edge and its strip of colour
// are there either way: beside the hidden sidebar the edge runs down a narrow column (#strip).
$closed = setting('sidebar') === 'closed';
$hidden = fn(bool $hide) => $hide ? ' style="display: none"' : ''; ?>
<div id="fold"><div id="fold-show"<?= $hidden(!$closed) ?>><a href="<?= h(url(array_merge($_GET, ['sidebar' => 'open']))) ?>" onclick="return fold(false)" title="Show the sidebar"><img src="<?= img('show.png') ?>" srcset="<?= img('show-2x.png') ?> 2x" width="24" height="30" border="0" class="nav" alt="&raquo;"></a></div></div>
<table id="banner" width="100%" border="0" cellspacing="0" cellpadding="8" bgcolor="#001840" background="<?= img('banner.png') ?>"><tr>
<td height="72" nowrap><font color="#ffffff" size="6" face="Arial Black, Arial, Helvetica"><b><i>ZFS Navigator</i></b></font><br>
<font color="#ffff00"><b>on <?= h($host) ?></b></font></td>
</tr></table>
<table width="100%" border="0" cellspacing="0" cellpadding="0"><tr><td height="10"></td></tr></table>
<table width="100%" border="0" cellspacing="0" cellpadding="0"><tr>
<td id="strip" width="24" background="<?= img('edge.png') ?>"<?= $hidden(!$closed) ?>><table width="24" border="0" cellspacing="0" cellpadding="0"><tr><td>&nbsp;</td></tr></table></td>
<td id="side" width="204" valign="top" background="<?= img('edge.png') ?>" nowrap<?= $hidden($closed) ?>>
<table width="204" border="0" cellspacing="0" cellpadding="0">
<?php // Navigation: an index tab per page in its own colour, a photo fading into it and its name
// drawn on it (art/make.py), as wide as the sidebar. The open one (the current page; the
// dataset and pool pages count as Pools & Datasets) is pressed in, and a strip of its colour
// (img/NAME-band.png) fades out rightwards down the page's edge. The edge itself runs on down
// the bare grey above and below the tabs (img/edge.png).
$nav = ['home' => ['platter', 'Pools &amp; Datasets', './', '']];
foreach ($poolNames as $pn)                    // with several pools, each button says which
    $nav["health:$pn"] = ['dashboard', 'Performance &amp; Health' . (count($poolNames) > 1 ? ': ' . h($pn) : ''),
                          pageUrl('health.php', ['pool' => $pn]), count($poolNames) > 1 ? h($pn) : ''];
$nav['schedule'] = ['clock', 'Snapshot schedule', pageUrl('schedule.php'), ''];
$here = match ($view) { 'health' => "health:$healthPool", 'ds', 'pool' => 'home', default => $view };
$band = isset($nav[$here]) ? $nav[$here][0] : '';  // no tab open (a missing page): no strip
// The other tabs run under the page: their right ends tuck beneath its edge. The ones just
// above and below the open tab (with no caption between) have its curve cut across their
// corner, in its colour; above the first tab and below the last there is
// room for the curve on the bare grey (-head, -foot).
$keys = array_keys($nav);
$at = array_search($here, $keys, true);
$next = [];
if ($at !== false && $at > 0 && $nav[$keys[$at - 1]][3] === '') $next[$keys[$at - 1]] = "-above-$band";
if ($at !== false && $nav[$here][3] === '' && isset($keys[$at + 1])) $next[$keys[$at + 1]] = "-below-$band";
?>
  <tr><td height="16"><?php if ($here === $keys[0]): ?><img src="<?= img("$band-head.png") ?>" srcset="<?= img("$band-head-2x.png") ?> 2x" width="204" height="16" border="0" class="nav" alt=""><?php endif; ?></td></tr>
<?php
foreach ($nav as $v => [$pic, $label, $href, $caption]):
    $open = $here === $v;
    $file = $pic . ($open ? '-on' : $next[$v] ?? '');   // and a double-size copy for sharp screens
    $face = "<img src=\"" . img("$file.png") . "\" srcset=\"" . img("$file-2x.png") . " 2x\" width=\"204\" height=\"76\" border=\"0\" class=\"nav\" alt=\"$label\">";
    if (!$open || $view === 'ds' || $view === 'pool') $face = '<a href="' . h($href) . "\">$face</a>"; ?>
  <tr><td><?= $face ?></td></tr>
<?php if ($caption !== ''): ?>  <tr><td align="center"><b><?= $caption ?></b></td></tr>
<?php endif; ?>
<?php endforeach; ?>
  <tr><td height="16"><?php if ($here === end($keys)): ?><img src="<?= img("$band-foot.png") ?>" srcset="<?= img("$band-foot-2x.png") ?> 2x" width="204" height="16" border="0" class="nav" alt=""><?php endif; ?></td></tr>
</table>
<?php // The display settings, in a grey tab that is always pressed in, and below it the tab that folds
// the whole sidebar away. They stay at the bottom of the window while the page scrolls: sticky,
// held no higher than their own height (250 + 30), the same room below them as the tabs have
// above (16) and the body's margin (8) above the window's bottom. In a window too short for that they start just below the tabs, so never cover them. ?>
<div id="settings"><table width="204" border="0" cellspacing="0" cellpadding="0">
  <tr><td><img src="<?= img('settings-top.png') ?>" srcset="<?= img('settings-top-2x.png') ?> 2x" width="204" height="14" border="0" class="nav" alt=""></td></tr>
  <tr><td id="settings-side" height="222" valign="top" background="<?= img('settings-side.png') ?>"><table border="0" cellspacing="0" cellpadding="0"><tr><td width="12"></td><td>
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
  </td><td width="14"></td></tr></table></td></tr>
  <tr><td><img src="<?= img('settings-bottom.png') ?>" srcset="<?= img('settings-bottom-2x.png') ?> 2x" width="204" height="14" border="0" class="nav" alt=""></td></tr>
  <tr><td><a href="<?= h(url(array_merge($_GET, ['sidebar' => 'closed']))) ?>" onclick="return fold(true)" title="Hide the sidebar"><img src="<?= img('hide.png') ?>" srcset="<?= img('hide-2x.png') ?> 2x" width="204" height="30" border="0" class="nav" alt="&laquo; Hide"></a></td></tr>
  <tr><td height="16"></td></tr>
</table></div>
</td>
<?php // The page: a sheet of paper from the sidebar's edge rightwards, outlined, its right-hand corners
// rounded. It is two cells, the open tab's strip of colour (over the same paper) and the content,
// whose paper starts 32 px in so that the two join. ?>
<td id="band" width="32" background="<?= img('paper.png') ?>"<?php if ($band !== ''): ?> style="background-image: url(<?= img("$band-band.png") ?>), url(<?= img('paper.png') ?>)"<?php endif; ?>><table width="32" border="0" cellspacing="0" cellpadding="0"><tr><td></td></tr></table></td>
<td id="page" valign="top" background="<?= img('paper.png') ?>"><table width="100%" border="0" cellspacing="0" cellpadding="10"><tr><td>
