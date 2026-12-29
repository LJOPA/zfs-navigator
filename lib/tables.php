<?php
// ZFS Navigator: the data-table style, icons and section bars, and the property and snapshot tables.
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

// Cell with a raw sort key for the client-side sorter.
function td($shown, $key = null, string $align = ''): string {
    $k = $key === null ? '' : ' data-k="' . h($key) . '"';
    return '<td' . $k . ($align ? " align=\"$align\"" : '') . ' nowrap>' . $shown . '</td>';
}

// Data tables: one outline (an outer one-cell table, as in barFrame()), no lines between
// cells, a warm grey header row and rows striped with shade(). Open with TABLE plus any attributes
// and '>', close with TABLE_END. The sort/filter script re-stripes rows after it moves them.
const TABLE = '<table border="1" cellspacing="0" cellpadding="0"><tr><td>'
            . '<table border="0" cellspacing="0" cellpadding="4" bgcolor="#ffffff"';
const TABLE_END = '</table></td></tr></table>';
// A single boxed cell (the health status, `zpool status` output).
const BOX = '<table border="1" cellspacing="0" cellpadding="4" bgcolor="#ffffff"';

// Background of the $i-th body row (counting from 0).
function shade(int $i): string {
    return $i % 2 ? '#e0ffff' : '#ffffff';
}

// A picture from img/ (drawn by art/make.py). Decoration only: the text beside it says what it is.
// The address of a picture in img/, stamped with the file's time: browsers keep pictures without
// asking again, so after an update they would mix old ones with new under the same name.
function img(string $file): string {
    $time = @filemtime(dirname(__DIR__) . "/img/$file");
    return "img/$file" . ($time ? "?$time" : '');
}

function icon(string $name, int $size = 16): string {
    return "<img src=\"" . img("$name.png") . "\" width=\"$size\" height=\"$size\" border=\"0\" align=\"absmiddle\" alt=\"\">";
}

// The small icon for a dataset: an open folder for a pool's root, a volume, or a folder.
function dsIcon(string $name): string {
    global $datasets;
    $type = null;
    foreach ($datasets ?? [] as $d) if ($d[0] === $name) { $type = $d[1]; break; }
    return icon(!str_contains($name, '/') ? 'root16' : ($type === 'volume' ? 'volume16' : 'fs16'));
}

// A section's title bar: a large icon and the title (HTML) in white on a colour. Its margins
// (class "bar" in header.php) give the same space above and below whatever is next to it.
function sectionBar(string $title, string $icon, string $colour): string {
    return "<table class=\"bar\" width=\"100%\" border=\"0\" cellspacing=\"0\" cellpadding=\"5\" bgcolor=\"$colour\"><tr>"
         . '<td width="32">' . icon($icon, 32) . "</td><td><font color=\"#ffffff\" size=\"5\"><b><i>$title</i></b></font></td></tr></table>";
}

// A heading within a section (HTML), e.g. one per dataset or graph group.
function subHead(string $html): string {
    return "<p><font size=\"3\"><b>$html</b></font></p>";
}

// An explanatory paragraph (HTML), kept to a readable width.
function note(string $html): string {
    return "<p class=\"note\">$html</p>";
}

// Properties in two tables: set here (local or received) first, then inherited and defaults.
function propTable(array $props): string {
    $groups = ['Configured here' => [], 'Inherited &amp; defaults' => []];
    foreach ($props as $p) {
        $p += [null, '', '-'];
        $set = $p[2] === 'local' || $p[2] === 'received';
        $groups[$set ? 'Configured here' : 'Inherited &amp; defaults'][] = $p;
    }
    ob_start(); ?>
<p>Filter properties: <input type="text" size="30" data-filter="props"></p>
<?php foreach ($groups as $title => $list): ?>
<h3><?= $title ?> (<?= count($list) ?>)</h3>
<?php if (!$list): ?>
<p><i>None.</i></p>
<?php continue; endif; ?>
<?= TABLE ?> class="sortable" data-group="props">
  <thead><tr bgcolor="#d4d0c8"><th data-sort="s">Property</th><th data-sort="s">Value</th><th data-sort="s">Source</th></tr></thead>
  <tbody>
<?php foreach ($list as $i => [$name, $val, $src]): ?>
  <tr bgcolor="<?= shade($i) ?>">
    <td><?= h($name) ?></td>
    <td><tt><?= h($val) ?></tt></td>
    <td><?= h($src) ?></td>
  </tr>
<?php endforeach; ?>
  </tbody>
<?= TABLE_END ?>
<?php endforeach;
    return ob_get_clean();
}

function snapTable(array $list): string {
    usort($list, fn($a, $b) => $b[3] <=> $a[3]);
    ob_start(); ?>
<?= TABLE ?> class="sortable" id="snaps">
  <thead><tr bgcolor="#d4d0c8">
    <th data-sort="s">Snapshot</th><th data-sort="n">Holds</th><th data-sort="n">Unique</th><th data-sort="n">Refer</th><th data-sort="n">Created</th>
  </tr></thead>
  <tbody>
<?php foreach ($list as $i => [$name, $used, $refer, $ctime]):
    $sn = explode('@', $name, 2)[1];
    $held = $GLOBALS['HELD'][$name] ?? 0; ?>
  <tr bgcolor="<?= shade($i) ?>">
    <?= td('<tt>' . h($sn) . '</tt>', $sn) ?>
    <?= td('<tt>' . size($held) . '</tt>', $held, 'right') ?>
    <?= td('<tt>' . size($used) . '</tt>', $used, 'right') ?>
    <?= td('<tt>' . size($refer) . '</tt>', $refer, 'right') ?>
    <?= td('<tt>' . when($ctime) . '</tt>', $ctime) ?>
  </tr>
<?php endforeach; ?>
  </tbody>
<?= TABLE_END ?>
<?php return ob_get_clean();
}
