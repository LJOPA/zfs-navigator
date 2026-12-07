<?php
// ZFS Navigator: shared helpers and the display settings.
// Only runs `zpool list/status/get/iostat` and `zfs list/get`; never changes anything.
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

const ZFS = '/sbin/zfs';
const ZPOOL = '/sbin/zpool';

function run(string $bin, array $args): array {
    $cmd = $bin . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
    exec($cmd, $out, $rc);
    return [$rc, $out];
}

function rows(string $bin, array $args): array {
    [$rc, $out] = run($bin, $args);
    if ($rc !== 0) return [];
    return array_map(fn($l) => explode("\t", $l), array_filter($out, 'strlen'));
}

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES); }

// Every parameter is a plain string: drop arrays (?r[]=x), which would otherwise reach code
// expecting strings and end in a TypeError.
$_GET = array_filter($_GET, 'is_string');

// Display settings, each picked with ?name=value, kept in a zfs<name> cookie (first value is
// the default), then redirected away so the URL stays clean:
//   units:   1024 = binary prefixes (IEC: KiB, GiB…), 1000 = decimal prefixes (SI: kB, GB…)
//   scale:   cylinder section heights linear or logarithmic in bytes
//   bands:   cylinder snapshot space grouped by frequency (from the name) or by age
//   sidebar: open or closed (hidden, buttons and settings both)
const SETTINGS = ['units' => ['1024', '1000'], 'scale' => ['linear', 'log'], 'bands' => ['freq', 'age'],
                  'sidebar' => ['open', 'closed']];
// The settings cookies' path: the app's folder, so every page shares them (footer.php's fold()
// sets the sidebar one from the page too).
function cookiePath(): string { return rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/'; }
if (array_intersect_key($_GET, SETTINGS)) {
    $q = $_GET;
    foreach (SETTINGS as $name => $allowed) {
        if (!isset($q[$name])) continue;
        if (in_array($q[$name], $allowed, true))
            setcookie("zfs$name", $q[$name], ['expires' => time() + 10 * 365 * 86400,
                'path' => cookiePath(), 'samesite' => 'Lax']);
        unset($q[$name]);
    }
    $self = basename($_SERVER['SCRIPT_NAME']);     // back to the same page
    header('Location: ' . ($q ? '?' . http_build_query($q) : ($self === 'index.php' ? './' : $self)), true, 303);
    exit;
}
function setting(string $name): string {
    $v = $_COOKIE["zfs$name"] ?? '';
    return in_array($v, SETTINGS[$name], true) ? $v : SETTINGS[$name][0];
}
$BASE = (int)setting('units');

function size($b): string {
    global $BASE;
    if (!is_numeric($b)) return h($b);
    $u = $BASE === 1000 ? ['B', 'kB', 'MB', 'GB', 'TB', 'PB'] : ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
    $i = 0;
    $b = (float)$b;
    while ($b >= $BASE && $i < count($u) - 1) { $b /= $BASE; $i++; }
    return ($i ? number_format($b, $b < 10 ? 2 : ($b < 100 ? 1 : 0)) : (int)$b) . '&nbsp;' . $u[$i];
}

function when($t): string { return is_numeric($t) ? date('Y-m-d H:i', (int)$t) : h($t); }

function url(array $q): string { return '?' . http_build_query($q); }

// A link to another page: index.php (as ./, which also answers the ?png= pictures),
// dataset.php?ds=, pool.php?pool=, health.php?pool= or schedule.php.
function pageUrl(string $page, array $q = []): string { return $page . ($q ? url($q) : ''); }

// How much room $bytes gets in the cylinder: the size itself, or with the log scale
// setting log10(1 + KiB), so small amounts still show next to large ones. Bars stay linear.
function weight(float $bytes): float {
    if ($bytes <= 0) return 0;
    return setting('scale') === 'log' ? log10(1 + $bytes / 1024) : $bytes;
}

// A bar's cells inside one outline: an outer one-cell table draws the border, the inner borderless
// table holds the cells, so there's no divider where the fill meets the rest.
function barFrame(string $cells, int $width): string {
    return "<table width=\"$width\" border=\"1\" cellspacing=\"0\" cellpadding=\"0\"><tr><td>"
         . "<table width=\"100%\" border=\"0\" cellspacing=\"0\" cellpadding=\"0\"><tr>$cells</tr></table></td></tr></table>";
}

// A 90s bar graph of $used out of $total: a two-cell table whose filled cell's width is
// the share. Its colour goes by the real share: yellow from 80%, red from 90%. $w pixels wide.
function bar(float $used, float $total, int $w = 120): string {
    $real = $total > 0 ? 100 * $used / $total : 0;
    $pct = (int)max(0, min(100, round($real)));
    $col = $real >= 90 ? '#ff0000' : ($real >= 80 ? '#ffcc00' : '#000080');
    $fill = $pct > 0 ? "<td width=\"$pct%\" bgcolor=\"$col\">&nbsp;</td>" : '';
    $rest = $pct < 100 ? '<td bgcolor="#ffffff">&nbsp;</td>' : '';
    return barFrame($fill . $rest, $w);
}
