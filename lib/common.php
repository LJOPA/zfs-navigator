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

// The empty part of a bar: the warm grey of the table headings. Bars have no outline, so this is what
// shows their full length, on white and striped rows alike.
const BAR_EMPTY = '#d4d0c8';

// A flat bar without a border, a line of text high: a one-row table with a cell for each [share (0 to 1),
// colour] of $parts, and BAR_EMPTY for what they leave. It fills its column but is at least $min pixels
// wide, widening the column if need be; the browser works that out. With $fill false it is just $min wide.
// Anything from 0.05% up shows as at least a pixel.
function flatBar(array $parts, int $min, bool $fill = true): string {
    $cells = '';
    $left = 1000;                                  // tenths of a percent
    $cell = fn(int $w, string $c) => $w > 0 ? '<td width="' . ($w / 10) . "%\" bgcolor=\"$c\"><img width=\"1\" height=\"15\" align=\"top\" alt=\"\"></td>" : '';
    foreach ($parts as [$share, $colour]) {
        $w = min($left, (int)round(1000 * max(0, $share)));
        $left -= $w;
        $cells .= $cell($w, $colour);
    }
    $width = $fill ? "width=\"100%\" style=\"min-width: {$min}px\"" : "width=\"$min\"";
    return "<table $width border=\"0\" cellspacing=\"0\" cellpadding=\"0\"><tr>" . $cells . $cell($left, BAR_EMPTY) . '</tr></table>';
}

// A 90s bar graph of $used out of $total. Its colour goes by the share: yellow from 80%, red from 90%. At least $min pixels wide.
function bar(float $used, float $total, int $min = 120): string {
    $share = $total > 0 ? $used / $total : 0;
    return flatBar([[$share, $share >= 0.9 ? '#ff0000' : ($share >= 0.8 ? '#ffcc00' : '#000080')]], $min);
}
