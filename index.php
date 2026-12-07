<?php
// ZFS Navigator, a read-only ZFS browser: pools, datasets, properties and snapshots.
// Only runs `zpool list/status/get` and `zfs list/get`; never changes anything.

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
//   sidebar: open or closed
const SETTINGS = ['units' => ['1024', '1000'], 'scale' => ['linear', 'log'], 'bands' => ['freq', 'age'],
                  'sidebar' => ['open', 'closed']];
if (array_intersect_key($_GET, SETTINGS)) {
    $q = $_GET;
    foreach (SETTINGS as $name => $allowed) {
        if (!isset($q[$name])) continue;
        if (in_array($q[$name], $allowed, true))
            setcookie("zfs$name", $q[$name], ['expires' => time() + 10 * 365 * 86400,
                'path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/', 'samesite' => 'Lax']);
        unset($q[$name]);
    }
    header('Location: ' . ($q ? '?' . http_build_query($q) : './'), true, 303);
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
// the share. Its colour goes by the real share: yellow from 80%, red from 90%.
function bar(float $used, float $total): string {
    $real = $total > 0 ? 100 * $used / $total : 0;
    $pct = (int)max(0, min(100, round($real)));
    $col = $real >= 90 ? '#ff0000' : ($real >= 80 ? '#ffcc00' : '#000080');
    $fill = $pct > 0 ? "<td width=\"$pct%\" bgcolor=\"$col\">&nbsp;</td>" : '';
    $rest = $pct < 100 ? '<td bgcolor="#ffffff">&nbsp;</td>' : '';
    return barFrame($fill . $rest, 120);
}

// --- The cylinder ----------------------------------------------------------------------
// $parent's space as a cylinder, stacked bottom up: each direct child dataset/volume
// (largest first), the parent's own data, then free space. Each section's snapshot space
// sits on top of its data, split into dithered groups (by frequency or age). Labels sit to the right, joined to their section by a
// leader line. Heights go by weight() (the cylinder scale setting) of raw bytes, so they add
// up exactly whatever the vdev geometry; labels show ZFS's figures (free: corrected for
// RAIDZ expansion). It is drawn as a PNG by GD (?png=1&of=NAME) so old browsers can show it;
// the page links its sections and labels with an image map.

const CYL_FONT = 5, CYL_FONT2 = 3;  // GD built-in bitmap fonts: 9x15 (bold) and 7x13

function plainSize(float $b): string { return str_replace('&nbsp;', ' ', size($b)); }

// Everything both the page (image map) and the PNG need. Null when $parent has no children.
function cylinderLayout(string $parent, array $datasets): ?array {
    $by = array_column($datasets, null, 0);
    $kids = array_values(array_filter($datasets, fn($d) =>
        ($i = strrpos($d[0], '/')) !== false && substr($d[0], 0, $i) === $parent));
    if (!$kids || !isset($by[$parent])) return null;
    usort($kids, fn($a, $b) => $b[2] <=> $a[2]);

    // Sections: [name, link?, volume?, colour, data bytes, snapshot bytes, raw bytes per shown byte,
    //            dataset whose own snapshots the snapshot bytes are]
    $k = rawBytes($parent, 1);
    $secs = [];
    foreach ($kids as $i => [$name, $type, $used, , , $usnap])
        $secs[] = [$name, true, $type === 'volume', DS_COLORS[$i % count(DS_COLORS)], max(0, $used - $usnap), (float)$usnap, $k, $name];
    $own = max(0, $by[$parent][2] - array_sum(array_column($kids, 2)));
    $ownSnap = min($own, (float)$by[$parent][5]);
    $secs[] = ["$parent itself", false, false, '#808080', $own - $ownSnap, $ownSnap, $k, $parent];
    $free = realFree($parent, (float)$by[$parent][3]);
    $secs[] = ['Free', false, false, '#ffffff', $free, 0, $free > 0 ? rawFreeOf($parent, (float)$by[$parent][3]) / $free : $k, null];

    // Each section is drawn as pieces, bottom up: its data (solid), then its snapshot space
    // split into groups (snapGroups()), each with its own dither pattern.
    $bytes = 0;
    $wsum = 0;
    $legend = [];
    foreach ($secs as &$s) {
        $s['groups'] = $s[5] > 0 && $s[7] !== null ? snapGroups($s[7], $s[5]) : [];
        $s['pieces'] = [[$s[4], null]];
        foreach ($s['groups'] as [$label, $v, $pat]) { $s['pieces'][] = [$v, $pat]; $legend[$label] = $pat; }
        $bytes += ($s[4] + $s[5]) * $s[6];
        foreach ($s['pieces'] as [$v]) $wsum += weight($v * $s[6]);
    }
    unset($s);
    $order = array_column(snapGroupOrder(), 0);
    uksort($legend, fn($a, $b) => array_search($b, $order) <=> array_search($a, $order));   // newest first
    $bytes = $bytes ?: 1;
    $wsum = $wsum ?: 1;

    $rx = 130; $ry = 30; $H = 480; $L = 6; $R = $L + 2 * $rx; $cx = $L + $rx;
    // Parts are drawn pieces, in "unrolled" body coordinates: u runs from $ry (top) to
    // $ry + $H (bottom); a pixel (x, y) on the front is at u = y - (front ellipse offset at x).
    $parts = [];
    $u = $ry + $H;
    $labels = [];
    foreach ($secs as $i => [0 => $name, 1 => $link, 2 => $vol, 3 => $col, 4 => $data, 5 => $snap, 6 => $rk,
                             'groups' => $groups, 'pieces' => $pieces]) {
        $bottom = $u;
        foreach ($pieces as [$v, $pat]) {
            if ($v <= 0) continue;
            $top = $u - $H * weight($v * $rk) / $wsum;
            $parts[] = ['top' => $top, 'bottom' => $u, 'rgb' => sscanf($col, '#%02x%02x%02x'), 'pat' => $pat];
            $u = $top;
        }
        $total = $data + $snap;
        $labels[] = [
            'at' => ($bottom + $u) / 2, 'top' => $u, 'bottom' => $bottom, 'link' => $link ? $name : null,
            'rgb' => sscanf($col, '#%02x%02x%02x'),
            'text' => $name . ($vol ? ' (volume)' : '') . ', ' . plainSize($total)
                    . ' (' . number_format(100 * $total * $rk / $bytes, 1) . '%)',
            'sub' => !$groups ? '' : plainSize($data) . ' data; snapshots: ' . implode(', ', array_map(
                         fn($g) => $g[0] . ' ' . plainSize($g[1]), array_reverse($groups))),   // e.g. "hourly 40.0 GiB"
        ];
    }

    // Snap every boundary to a whole pixel. The image depends only on these integers and the
    // label text, so the layout doubles as the cache key: it changes only when the picture would.
    foreach ($parts as &$p) { $p['top'] = (int)round($p['top']); $p['bottom'] = (int)round($p['bottom']); }
    unset($p);
    foreach ($labels as &$l) {
        $l['top'] = (int)round($l['top']); $l['bottom'] = (int)round($l['bottom']);
        $l['at'] = intdiv($l['top'] + $l['bottom'], 2);
    }
    unset($l);

    // Labels top to bottom, each at its section's height, pushed apart so none overlap.
    $labels = array_reverse($labels);
    $gap = 40; $minY = 10;
    $prev = $minY - $gap;
    foreach ($labels as &$l) { $l['y'] = max($l['at'], $prev + $gap); $prev = $l['y']; }
    unset($l);
    $maxY = max($H + 2 * $ry - 14, $prev);
    for ($i = count($labels) - 1, $next = $maxY + $gap; $i >= 0; $i--) {
        $labels[$i]['y'] = max($minY, min($labels[$i]['y'], $next - $gap));
        $next = $labels[$i]['y'];
    }
    // Leaders run right from each bracket, and when a label had to move they turn a square
    // corner up or down at a "jog" column. Leaders whose labels moved up take columns further
    // right the lower they are, and those moved down the higher they are, so none cross.
    $up = array_keys(array_filter($labels, fn($l) => $l['y'] < $l['at'] - 0.5));
    $down = array_reverse(array_keys(array_filter($labels, fn($l) => $l['y'] > $l['at'] + 0.5)));
    foreach ([$up, $down] as $group)
        foreach ($group as $n => $i) $labels[$i]['jog'] = $R + 26 + 8 * $n;
    $tx = $R + 26 + 8 * max(count($up), count($down), 1) + 16;   // label text
    $textW = 0;
    $fw = imagefontwidth(CYL_FONT); $fh = imagefontheight(CYL_FONT);
    foreach ($labels as &$l) {
        $w = strlen($l['text']) * $fw;
        $l['box'] = [$tx, (int)($l['y'] - $fh / 2), $tx + $w, (int)($l['y'] + $fh / 2)];
        $textW = max($textW, $w, strlen($l['sub']) * imagefontwidth(CYL_FONT2));
    }
    unset($l);

    // Legend for the snapshot patterns, in a row under the cylinder.
    $legendY = $H + 2 * $ry + 18;
    $legendW = $legend ? strlen('Snapshot space:') * imagefontwidth(CYL_FONT2) + 8
                       + array_sum(array_map(fn($l) => 30 + strlen($l) * imagefontwidth(CYL_FONT2) + 14, array_keys($legend))) : 0;

    return ['parent' => $parent, 'rx' => $rx, 'ry' => $ry, 'H' => $H, 'L' => $L, 'R' => $R, 'cx' => $cx, 'tx' => $tx,
            'w' => max($tx + $textW + 10, $L + $legendW),
            'h' => (int)max($H + 2 * $ry + 6, end($labels)['y'] + 30, $legend ? $legendY + 20 : 0),
            'parts' => $parts, 'labels' => $labels, 'legend' => $legend, 'legendY' => $legendY,
            'bands' => setting('bands')];
}

// Front-of-cylinder offset below the centre line at column $x.
function cylDy(array $c, float $x): float {
    $d = ($x - $c['cx']) / $c['rx'];
    return abs($d) >= 1 ? 0 : $c['ry'] * sqrt(1 - $d * $d);
}

// Snapshot groups, bottom (oldest / longest kept) to top (newest / most frequent), each with
// its dither: an int n means the colour ordered-dithered with white where the 4x4 Bayer value
// is below n (n/16 white, so lighter = newer), a scattered "dispersed-dot" dither. 'cluster' is
// a different kind, a halftone whose white pixels clump into 2x2 dots on a 4x4 grid, for any
// space that can't be put down to a snapshot (only if ZFS's figures don't add up, e.g. clones).
const UNATTRIBUTED = 'unattributed';
function snapGroupOrder(?string $bands = null): array {
    return ($bands ?? setting('bands')) === 'age'
        ? [[UNATTRIBUTED, 'cluster'], ['older', 3], ['1-4 weeks', 6], ['1-7 days', 9], ['< 1 day', 12]]
        : [[UNATTRIBUTED, 'cluster'], ['other', 1], ['yearly', 2], ['monthly', 3], ['weekly', 5],
           ['daily', 7], ['hourly', 11], ['frequent', 14]];
}

// Snapshot space held per snapshot, attributed to the YOUNGEST snapshot that references it:
// old data (changed or deleted since) is kept by a run of consecutive snapshots, from the one
// before it was written to the last one before it went, and is freed when the last of them,
// the youngest, is deleted (snapshots expiring oldest first, that is when it goes). For
// snapshot S with next snapshot N (or the live dataset after the last one):
//   held(S) = referenced(S) - referenced(N) + written(N)
// i.e. what S referenced, less what survived into N (N's referenced minus what N saw newly
// written). Per dataset these add up to its usedbysnapshots. Needs only zfs list/get.
// Returns [snapshot name => bytes].
function heldBySnapshot(array $snaps, array $datasets): array {
    $live = array_column($datasets, null, 0);
    $byDs = [];
    foreach ($snaps as $sn) $byDs[strstr($sn[0], '@', true)][] = $sn;
    $held = [];
    foreach ($byDs as $ds => $list) {
        usort($list, fn($a, $b) => (int)$a[5] <=> (int)$b[5]);        // by createtxg
        foreach ($list as $i => $sn) {
            $next = $list[$i + 1] ?? null;
            [$nRef, $nWritten] = $next ? [$next[2], $next[4]] : [$live[$ds][4] ?? 0, $live[$ds][8] ?? 0];
            $held[$sn[0]] = max(0, (float)$sn[2] - (float)$nRef + (float)$nWritten);
        }
    }
    return $held;
}

// $ds's own snapshot space ($total, its usedbysnapshots) split into groups, bottom up:
// [[label, bytes, pattern], ...]. Each snapshot's held space (heldBySnapshot()) goes to its
// group, by the frequency in its name (zfs-auto-snap_hourly-…) or by age.
function snapGroups(string $ds, float $total): array {
    global $snaps, $HELD;
    $byAge = setting('bands') === 'age';
    $sum = [];
    foreach ($snaps as [$name, , , $ctime]) {
        if (strstr($name, '@', true) !== $ds) continue;
        if ($byAge) {
            $age = time() - (int)$ctime;
            $g = $age < 86400 ? '< 1 day' : ($age < 7 * 86400 ? '1-7 days' : ($age < 30 * 86400 ? '1-4 weeks' : 'older'));
        } else {
            $g = preg_match('/(frequent|hourly|daily|weekly|monthly|yearly)/i', explode('@', $name, 2)[1], $m)
                ? strtolower($m[1]) : 'other';
        }
        $sum[$g] = ($sum[$g] ?? 0) + ($HELD[$name] ?? 0);
    }
    $rest = $total - array_sum($sum);
    if ($rest > 0.005 * $total) $sum[UNATTRIBUTED] = $rest;
    $out = [];
    foreach (snapGroupOrder() as [$g, $pat])
        if (($sum[$g] ?? 0) > 0) $out[] = [$g, $sum[$g], $pat];
    return $out;
}

const BAYER4 = [[0, 8, 2, 10], [12, 4, 14, 6], [3, 11, 1, 9], [15, 7, 13, 5]];
const CLUSTER4 = [[12, 5, 6, 13], [4, 0, 1, 7], [11, 3, 2, 8], [15, 10, 9, 14]];
// Is pixel (x, y) white in pattern $pat? $yoff is the column's curve offset, for 'cluster'.
function patWhite($pat, int $x, int $y, int $yoff = 0): bool {
    return $pat === 'cluster' ? CLUSTER4[($y - $yoff) & 3][$x & 3] < 4 : BAYER4[$y & 3][$x & 3] < $pat;
}

// The PNG, drawn a column at a time. In each pixel column every region (the lid, then each
// part) is one unbroken run of rows, found from pixel centres, so the picture is a few
// thousand vertical lines rather than one call per pixel. The outlines are worked out from
// the same runs, so shading can't spill past a line: edges are the 2px just inside the
// silhouette (judged against this column and the two either side), and the first row of each
// region below the top one is a 1px boundary. Body runs are shaded left to right like a lit
// cylinder; dithered runs get their white dots as one dashed line over the colour.
function cylinderImage(array $c) {
    $im = imagecreatetruecolor($c['w'], $c['h']);
    $bg = imagecolorallocate($im, 0xc0, 0xc0, 0xc0);
    $black = imagecolorallocate($im, 0, 0, 0);
    imagefill($im, 0, 0, $bg);
    $shade = function (array $rgb, float $m) use ($im) {
        $out = [];
        foreach ($rgb as $v) $out[] = (int)max(0, min(255, $m <= 1 ? $v * $m : $v + (255 - $v) * ($m - 1)));
        return imagecolorallocate($im, ...$out);   // truecolor: no palette to run out of
    };
    $parts = $c['parts'];
    $top = end($parts);
    $white = [255, 255, 255];
    $yoff = [];
    $row = fn(float $edge) => (int)ceil($edge - 0.5);   // first row whose centre is at or below $edge

    // Runs per column: [first row, last row, part, lid?], top to bottom.
    $cols = [];
    for ($x = $c['L']; $x <= $c['R']; $x++) {
        $dy = cylDy($c, $x + 0.5);
        if ($dy <= 0) continue;
        $runs = [[$row($c['ry'] - $dy), $row($c['ry'] + $dy) - 1, $top, true]];
        $yoff[$x] = (int)round($dy);
        foreach (array_reverse($parts) as $p)
            $runs[] = [$row($p['top'] + $dy), $row($p['bottom'] + $dy) - 1, $p, false];
        $runs = array_values(array_filter($runs, fn($r) => $r[1] >= $r[0]));
        $cols[$x] = ['lo' => $runs[0][0], 'hi' => end($runs)[1], 'runs' => $runs];
    }

    foreach ($cols as $x => ['lo' => $lo, 'hi' => $hi, 'runs' => $runs]) {
        // Rows inside the edge band: 2px from this column's ends and within both neighbours'.
        $in0 = $lo + 2; $in1 = $hi - 2;
        foreach ([-2, -1, 1, 2] as $k) {
            if (!isset($cols[$x + $k])) { $in0 = $hi + 1; break; }
            $in0 = max($in0, $cols[$x + $k]['lo']);
            $in1 = min($in1, $cols[$x + $k]['hi']);
        }
        if ($in0 > $in1) { imageline($im, $x, $lo, $x, $hi, $black); continue; }
        if ($in0 > $lo) imageline($im, $x, $lo, $x, $in0 - 1, $black);
        if ($in1 < $hi) imageline($im, $x, $in1 + 1, $x, $hi, $black);

        $t = ($x - $c['L']) / ($c['R'] - $c['L']);
        $body = 0.6 + 0.55 * exp(-(($t - 0.35) / 0.3) ** 2);   // dark edges, highlight left of centre
        foreach ($runs as [$s, $e, $p, $lid]) {
            $a = max($s, $in0);
            if ($s > $lo) { imagesetpixel($im, $x, $s, $black); $a = max($a, $s + 1); }
            $b = min($e, $in1);
            if ($a > $b) continue;
            $m = $lid ? 0.88 : $body;
            imageline($im, $x, $a, $x, $b, $shade($p['rgb'], $m));
            if ($p['pat'] !== null) {
                $dot = $shade($white, $m);
                $style = [];                                 // 12 rows: whole periods of the 4-row patterns
                for ($j = 0; $j < 12; $j++) $style[] = patWhite($p['pat'], $x, $a + $j, $yoff[$x]) ? $dot : IMG_COLOR_TRANSPARENT;
                imagesetstyle($im, $style);
                imageline($im, $x, $a, $x, $b, IMG_COLOR_STYLED);
            }
        }
    }

    // Labels. Each section gets a bracket on the cylinder's right edge spanning exactly its
    // height there (the front offset is 0 at the edge); its leader runs from the bracket's
    // middle to the label, squared off at the label's jog column if the label had to move.
    $link = imagecolorallocate($im, 0, 0, 0xee);
    $grey = imagecolorallocate($im, 0x30, 0x30, 0x30);
    $fh = imagefontheight(CYL_FONT);
    $bx = $c['R'] + 10;                                             // bracket spines
    foreach ($c['labels'] as $l) {
        $at = (int)round($l['at']); $ly = (int)round($l['y']);
        $t = (int)round($l['top']) + 2; $b = (int)round($l['bottom']) - 2;
        if ($b - $t >= 4) {
            imageline($im, $c['R'] + 4, $t, $bx, $t, $black);       // top end
            imageline($im, $bx, $t, $bx, $b, $black);               // spine
            imageline($im, $c['R'] + 4, $b, $bx, $b, $black);       // bottom end
        } else {
            imageline($im, $c['R'] + 4, $at, $bx, $at, $black);     // too thin for a bracket: a tick
        }
        if (isset($l['jog'])) {
            imageline($im, $bx, $at, $l['jog'], $at, $black);
            imageline($im, $l['jog'], $at, $l['jog'], $ly, $black);
            imageline($im, $l['jog'], $ly, $c['tx'] - 6, $ly, $black);
        } else {
            imageline($im, $bx, $at, $c['tx'] - 6, $at, $black);
        }
        $y1 = $ly - intdiv($fh, 2);
        imagestring($im, CYL_FONT, $c['tx'], $y1, $l['text'], $l['link'] ? $link : $black);
        if ($l['link']) imageline($im, $c['tx'], $y1 + $fh, $l['box'][2] - 1, $y1 + $fh, $link);
        if ($l['sub'] !== '') imagestring($im, CYL_FONT2, $c['tx'], $y1 + $fh + 3, $l['sub'], $grey);
    }

    // Legend: one swatch per snapshot group present, in a neutral grey with its pattern.
    if ($c['legend']) {
        $fw2 = imagefontwidth(CYL_FONT2);
        $ly = $c['legendY'];
        $lx = $c['L'];
        imagestring($im, CYL_FONT2, $lx, $ly, 'Snapshot space:', $black);
        $lx += strlen('Snapshot space:') * $fw2 + 8;
        $swatch = imagecolorallocate($im, 0x40, 0x40, 0x40);
        $dot = imagecolorallocate($im, 0xff, 0xff, 0xff);
        foreach ($c['legend'] as $label => $pat) {
            for ($y = $ly; $y < $ly + 13; $y++)
                for ($x = $lx; $x < $lx + 24; $x++)
                    imagesetpixel($im, $x, $y, patWhite($pat, $x, $y, $ly) ? $dot : $swatch);
            imagerectangle($im, $lx, $ly, $lx + 23, $ly + 12, $black);
            imagestring($im, CYL_FONT2, $lx + 30, $ly, $label, $black);
            $lx += 30 + strlen($label) * $fw2 + 14;
        }
    }
    return $im;
}

// The page side: the <img>, an image map linking each child's section and label, and a note.
function cylinder(string $parent, array $datasets): string {
    static $uid = 0;
    $c = cylinderLayout($parent, $datasets);
    if (!$c) return '';
    $uid++;
    $areas = '';
    foreach ($c['labels'] as $l) {
        if (!$l['link']) continue;
        $href = h(url(['ds' => $l['link']]));
        $alt = h($l['text']);
        $areas .= '<area shape="rect" coords="' . implode(',', $l['box']) . "\" href=\"$href\" alt=\"$alt\" title=\"$alt\">\n";
        $pts = [];                                  // the section's front face: top arc, then bottom arc back
        for ($i = 0; $i <= 8; $i++) { $x = $c['L'] + $i * ($c['R'] - $c['L']) / 8; $pts[] = (int)$x . ',' . (int)($l['top'] + cylDy($c, $x)); }
        for ($i = 8; $i >= 0; $i--) { $x = $c['L'] + $i * ($c['R'] - $c['L']) / 8; $pts[] = (int)$x . ',' . (int)($l['bottom'] + cylDy($c, $x)); }
        $areas .= '<area shape="poly" coords="' . implode(',', $pts) . "\" href=\"$href\" alt=\"$alt\" title=\"$alt\">\n";
    }
    $src = h(url(['png' => 1, 'of' => $parent, 'v' => cylinderKey($c)]));
    $note = 'Dithered sections are snapshot space, grouped ' . (setting('bands') === 'age' ? 'by age' : 'by frequency')
          . ': old data counts toward the youngest snapshot that still holds it, since that is the one whose '
          . 'deletion frees it (with snapshots expiring oldest first). '
          . 'Shares are of raw disk space. '
          . (setting('scale') === 'log'
             ? 'Logarithmic scale: section heights go by the log of their size, so small sections show but proportions do not.'
             : 'Linear scale: section heights are proportional to size.');
    return "<img src=\"$src\" width=\"{$c['w']}\" height=\"{$c['h']}\" border=\"0\" usemap=\"#cyl$uid\" alt=\"Space in " . h($parent) . "\">\n"
         . "<map name=\"cyl$uid\">\n$areas</map>\n<p><small>$note</small></p>";
}

// --- Space accounting and RAIDZ expansion -------------------------------------------
// ZFS reports dataset space "deflated": raw (on-disk, parity included) bytes times the
// vdev's deflate ratio, the data share of a 128K block (in 512ths). That ratio is fixed when
// the vdev is created and is NOT updated by RAIDZ expansion, while blocks written after an
// expansion are stored at the wider (better) ratio. So after an expansion `zfs list`
// understates free space, and counts newly written data low. Raw bytes stay exact, so the
// charts divide deflated figures by the vdev's ratio to get back to raw, and free space is
// worked out at the current width.

// Data share of a 128K block on a RAIDZ vdev, in 512ths: vdev_raidz_asize() and
// vdev_deflate_ratio in OpenZFS.
function raidzRatio(int $width, int $parity, int $ashift): int {
    $s = ((131072 - 1) >> $ashift) + 1;
    $a = $s + $parity * intdiv($s + $width - $parity - 1, $width - $parity);
    $a = intdiv($a + $parity, $parity + 1) * ($parity + 1);
    return intdiv(131072, ($a << $ashift) >> 9);
}

// A pool's space: raw size and free, the deflate ratio ZFS counts with ('old'), free space
// for new data at the current geometry ('free', slop taken off like ZFS does), ZFS's own
// figure ('zfsFree') and any expanded RAIDZ vdevs. Null if the vdevs can't be read.
// $status is poolStatus(): with it, only normal, special and dedup vdevs count, since log
// (and cache) space isn't part of the pool's size; without it, every top-level vdev does.
function geometry(string $pool, float $zfsFree, ?array $status): ?array {
    $get = rows(ZPOOL, ['get', '-Hp', '-o', 'name,property,value', 'parent,parity,numchildren,ashift,size', $pool, 'all-vdevs']);
    [$rc, $out] = run(ZPOOL, ['list', '-Hpv', '-o', 'name,size,free', $pool]);
    return geometryOf($pool, $zfsFree, $get, $rc === 0 ? $out : [], $status);
}

// geometry() from `zpool get` rows and `zpool list -Hpv` lines.
function geometryOf(string $pool, float $zfsFree, array $get, array $listLines, ?array $status): ?array {
    $props = [];
    foreach ($get as $r)
        if (count($r) === 3) $props[$r[0]][$r[1]] = $r[2];
    $classes = null;                              // top-level vdev => allocation class
    if (!empty($status['vdevs'])) {
        $classes = [];
        foreach (reset($status['vdevs'])['vdevs'] ?? [] as $name => $v) $classes[$name] = $v['class'] ?? 'normal';
    }
    $list = [];
    foreach ($listLines as $line) {
        $f = explode("\t", ltrim($line, "\t"));
        if (count($f) >= 3) $list[$f[0]] = $f;
    }
    $raw = $rawFree = $defl = $freeOld = $freeNew = 0;
    $expanded = [];
    foreach ($props as $name => $p) {
        if (($p['parent'] ?? '') !== $pool || !isset($list[$name]) || !is_numeric($list[$name][1])) continue;
        if ($classes !== null && !in_array($classes[$name] ?? '', ['normal', 'special', 'dedup'], true)) continue;
        [, $size, $free] = $list[$name];
        if ($size <= 0 || !is_numeric($p['size'] ?? '')) continue;
        $old = $p['size'] / $size;
        $new = $old;
        if (str_starts_with($name, 'raidz')) {
            $w = (int)$p['numchildren']; $par = (int)$p['parity']; $ash = (int)$p['ashift'];
            $now = raidzRatio($w, $par, $ash);
            $was = (int)round($old * 512);
            if ($now !== $was) {
                $new = $now / 512;
                $from = [];
                for ($x = $par + 1; $x < $w; $x++) if (raidzRatio($x, $par, $ash) === $was) $from[] = $x;
                $expanded[] = ['name' => $name, 'from' => count($from) === 1 ? $from[0] : null, 'to' => $w,
                               'old' => $old, 'new' => $new];
            }
        }
        $raw += $size; $rawFree += $free; $defl += $p['size'];
        $freeOld += $free * $old; $freeNew += $free * $new;
    }
    if ($raw <= 0) return null;
    $slop = max(0, $freeOld - $zfsFree);
    return ['raw' => $raw, 'rawFree' => $rawFree, 'old' => $defl / $raw, 'free' => max(0, $freeNew - $slop),
            'zfsFree' => $zfsFree, 'expanded' => $expanded];
}

function geo(string $ds): array {
    global $GEO;
    return $GEO[explode('/', $ds)[0]];
}

// Raw bytes behind a deflated ZFS figure.
function rawBytes(string $ds, float $bytes): float { return $bytes / geo($ds)['old']; }

// A dataset's free space for new data: the corrected pool figure, unless a quota (or the
// parent's) holds it below what the pool has.
function realFree(string $ds, float $avail): float {
    $g = geo($ds);
    return $avail >= $g['zfsFree'] ? $g['free'] : $avail;
}

// The same in raw bytes, for charts.
function rawFreeOf(string $ds, float $avail): float {
    $g = geo($ds);
    return $avail >= $g['zfsFree'] ? $g['rawFree'] : $avail / $g['old'];
}

function expansionNote(string $pool): string {
    global $GEO;
    $g = $GEO[$pool] ?? null;
    if (!$g || !$g['expanded']) return '';
    $parts = [];
    foreach ($g['expanded'] as $e)
        $parts[] = h($e['name']) . ' was expanded' . ($e['from'] ? " from {$e['from']}" : '') . " to {$e['to']} disks";
    $e = $g['expanded'][0];
    $s = fn($b) => str_replace('&nbsp;', ' ', size($b));
    return '<p><small><b>RAIDZ expansion:</b> in ' . h($pool) . ', ' . implode('; ', $parts) . '. '
         . sprintf('ZFS still counts all space at the old data share (%.1f%% of raw) and so reports %s free, '
                 . 'but new data is stored at the current share (%.1f%%), so about <b>%s</b> is really free. ',
                   100 * $e['old'], $s($g['zfsFree']), 100 * $e['new'], $s($g['free']))
         . sprintf('Dataset sizes are ZFS\'s own figures, which count data written since the expansion about %.0f%% low. ',
                   100 * (1 - $e['old'] / $e['new']))
         . 'Shares and chart sizes use raw disk space, which is exact.</small></p>';
}

// Dataset colours, shared by the cylinder and the coverage charts: siblings (children of one parent)
// take palette colours in order of size, largest first; a pool's root is grey.
const DS_COLORS = ['#000080', '#800000', '#008080', '#808000', '#800080', '#008000', '#0000ff', '#ff6600', '#990066', '#336699'];
function dsColour(string $ds, array $datasets): string {
    $i = strrpos($ds, '/');
    if ($i === false) return '#808080';
    $parent = substr($ds, 0, $i);
    $sibs = array_values(array_filter($datasets, fn($d) => ($j = strrpos($d[0], '/')) !== false && substr($d[0], 0, $j) === $parent));
    usort($sibs, fn($a, $b) => $b[2] <=> $a[2]);
    $n = array_search($ds, array_column($sibs, 0), true);
    return DS_COLORS[($n === false ? 0 : $n) % count(DS_COLORS)];
}

// --- Snapshot schedule ------------------------------------------------------------------
// The schedule comes from zfstools' cron lines (`zfs-auto-snapshot [-dknpuv] [-P pool]
// INTERVAL KEEP`) in the system crontabs, which are world-readable; which datasets each
// interval covers from the com.sun:auto-snapshot[:INTERVAL] properties, as zfstools reads them.
// Times are the server's (cron's) local time.

// ctype_digit() without the ctype extension (not installed on every PHP build).
function isDigits(string $s): bool { return preg_match('/^[0-9]+$/', $s) === 1; }

const CRON_FILES = ['/etc/crontab', '/etc/cron.d/*', '/usr/local/etc/cron.d/*'];
const CRON_MACROS = ['@hourly' => '0 * * * *', '@daily' => '0 0 * * *', '@midnight' => '0 0 * * *',
                     '@weekly' => '0 0 * * 0', '@monthly' => '0 0 1 * *', '@yearly' => '0 0 1 1 *', '@annually' => '0 0 1 1 *'];

// One cron field ("*", "5", "1-5", "*/15", "0,30", "mon", …) as a set of allowed values.
function cronSet(string $f, int $lo, int $hi): array {
    $f = str_ireplace(['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'], ['0', '1', '2', '3', '4', '5', '6'], $f);
    $f = str_ireplace(['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'],
                      ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12'], $f);
    $out = [];
    foreach (explode(',', $f) as $part) {
        $step = 1;
        $stepped = str_contains($part, '/');
        if ($stepped) { [$part, $step] = explode('/', $part, 2); $step = max(1, (int)$step); }
        if ($part === '*') { $a = $lo; $b = $hi; }
        elseif (str_contains($part, '-')) { [$a, $b] = array_map('intval', explode('-', $part, 2)); }
        else { $a = (int)$part; $b = $stepped ? $hi : $a; }
        for ($v = $a; $v <= $b; $v += $step) $out[$v] = true;
    }
    return $out;
}

function cronSpec(string $fields): array {
    [$m, $h, $dom, $mon, $dow] = preg_split('/\s+/', trim($fields));
    $dows = cronSet($dow, 0, 7);
    if (isset($dows[7])) $dows[0] = true;
    return ['m' => cronSet($m, 0, 59), 'h' => cronSet($h, 0, 23), 'dom' => cronSet($dom, 1, 31),
            'mon' => cronSet($mon, 1, 12), 'dow' => $dows, 'either' => $dom !== '*' && $dow !== '*'];
}

// The first time after $t that a cron spec fires (skipping whole months, days, hours that can't).
function cronNext(array $c, int $t): ?int {
    $t = (intdiv($t, 60) + 1) * 60;
    for ($i = 0; $i < 20000; $i++) {
        [$Y, $M, $D, $H, $I, $W] = array_map('intval', explode(' ', date('Y n j G i w', $t)));
        if (!isset($c['mon'][$M])) { $t = mktime(0, 0, 0, $M + 1, 1, $Y); continue; }
        $day = $c['either'] ? isset($c['dom'][$D]) || isset($c['dow'][$W]) : isset($c['dom'][$D]) && isset($c['dow'][$W]);
        if (!$day) { $t = mktime(0, 0, 0, $M, $D + 1, $Y); continue; }
        if (!isset($c['h'][$H])) { $t = mktime($H + 1, 0, 0, $M, $D, $Y); continue; }
        if (!isset($c['m'][$I])) { $t += 60; continue; }
        return $t;
    }
    return null;
}

// zfstools cron entries: [interval, keep, cron fields, spec, file, keepsEmpty (-k), pool (-P) or null].
function snapSchedule(): array {
    $out = [];
    foreach (CRON_FILES as $pattern) {
        foreach (glob($pattern) ?: [] as $file) {
            foreach (@file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, 'zfs-auto-snapshot')) continue;
                $tok = preg_split('/\s+/', $line);
                if ($tok[0][0] === '@') {
                    if (!isset(CRON_MACROS[$tok[0]])) continue;
                    $fields = CRON_MACROS[$tok[0]];
                    $rest = array_slice($tok, 2);                       // skip the user
                } else {
                    if (count($tok) < 7) continue;
                    $fields = implode(' ', array_slice($tok, 0, 5));
                    $rest = array_slice($tok, 6);
                }
                while ($rest && !str_contains($rest[0], 'zfs-auto-snapshot')) array_shift($rest);
                array_shift($rest);
                $opts = ''; $pool = null; $args = [];
                for ($i = 0; $i < count($rest); $i++) {
                    if ($rest[$i] === '-P') { $pool = $rest[++$i] ?? null; continue; }
                    if ($rest[$i][0] === '-') { $opts .= substr($rest[$i], 1); continue; }
                    $args[] = $rest[$i];
                }
                if (count($args) < 2 || !isDigits($args[1])) continue;
                $out[] = ['interval' => $args[0], 'keep' => (int)$args[1], 'fields' => $fields,
                          'spec' => cronSpec($fields), 'file' => $file, 'keepEmpty' => str_contains($opts, 'k'), 'pool' => $pool];
            }
        }
    }
    return $out;
}

// [dataset => [interval => bool]]: whether zfstools snapshots it at that interval.
function snapEligible(array $schedule, array $dsNames): array {
    $props = ['com.sun:auto-snapshot'];
    foreach ($schedule as $s) $props[] = 'com.sun:auto-snapshot:' . $s['interval'];
    $v = [];
    foreach (rows(ZFS, ['get', '-H', '-o', 'name,property,value', '-t', 'filesystem,volume', implode(',', array_unique($props))]) as $r)
        if (count($r) === 3) $v[$r[0]][$r[1]] = $r[2];
    $out = [];
    foreach ($dsNames as $ds) {
        foreach ($schedule as $s) {
            if ($s['pool'] !== null && explode('/', $ds)[0] !== $s['pool']) { $out[$ds][$s['interval']] = false; continue; }
            $own = $v[$ds]['com.sun:auto-snapshot:' . $s['interval']] ?? '-';
            $out[$ds][$s['interval']] = $own === 'true' || ($own !== 'false' && ($v[$ds]['com.sun:auto-snapshot'] ?? '-') === 'true');
        }
    }
    return $out;
}

// "every hour at :00", "daily at 00:07", … for the common shapes; otherwise the cron fields.
function cronText(string $fields): string {
    [$m, $h, $dom, $mon, $dow] = preg_split('/\s+/', trim($fields));
    $days = ['Sundays', 'Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays', 'Sundays'];
    $at = isDigits($m) && isDigits($h) ? sprintf('%02d:%02d', $h, $m) : null;
    if (isDigits($m) && $h === '*' && $dom === '*' && $mon === '*' && $dow === '*') return sprintf('every hour at :%02d', $m);
    if ($at && $dom === '*' && $mon === '*' && $dow === '*') return "daily at $at";
    if ($at && $dom === '*' && $mon === '*' && isDigits($dow)) return $days[(int)$dow] . " at $at";
    if ($at && isDigits($dom) && $mon === '*' && $dow === '*') return "day $dom of each month at $at";
    if (preg_match('#^\*/(\d+)$#', $m) && $h === '*' && $dom === '*' && $mon === '*' && $dow === '*') return 'every ' . substr($m, 2) . ' minutes';
    return "cron: $fields";
}

// Rough length of a span of seconds: "45 min", "24 hours", "7 days", "4 weeks", "6 months".
function spanText(float $s): string {
    if ($s < 5400) return round($s / 60) . ' min';
    if ($s < 2 * 86400) return round($s / 3600) . ' hours';
    if ($s < 14 * 86400) return round($s / 86400) . ' days';
    if ($s < 60 * 86400) return round($s / (7 * 86400)) . ' weeks';
    if ($s < 730 * 86400) return round($s / (30.44 * 86400)) . ' months';
    return round($s / (365.25 * 86400), 1) . ' years';
}

// The interval in a zfstools snapshot name (zfs-auto-snap_hourly-…), or null.
function snapInterval(string $snapName): ?string {
    return preg_match('/zfs-auto-snap_([a-z0-9]+)-/i', explode('@', $snapName, 2)[1] ?? '', $m) ? $m[1] : null;
}

// Everything the schedule page needs: per scheduled interval its period,
// how far back KEEP runs reach, next run; per dataset its lanes with existing snapshots.
function scheduleModel(array $datasets, array $snaps): array {
    $now = time();
    $sched = snapSchedule();
    foreach ($sched as &$s) {
        $a = cronNext($s['spec'], $now);
        $b = $a ? cronNext($s['spec'], $a) : null;
        $s['next'] = $a;
        $s['period'] = $a && $b ? $b - $a : 0;
        $s['reach'] = $s['period'] * $s['keep'];
    }
    unset($s);
    $eligible = snapEligible($sched, array_column($datasets, 0));
    $have = [];                                     // [ds][interval] => [creation, …] newest first
    foreach ($snaps as $sn) {
        $iv = snapInterval($sn[0]);
        if ($iv !== null) $have[strstr($sn[0], '@', true)][$iv][] = ['name' => $sn[0], 't' => (int)$sn[3]];
    }
    foreach ($have as &$byIv) foreach ($byIv as &$list) usort($list, fn($x, $y) => $y['t'] <=> $x['t']);
    unset($byIv, $list);
    $lanes = [];
    foreach ($datasets as [$ds]) {
        foreach ($sched as $s) {
            $on = $eligible[$ds][$s['interval']] ?? false;
            $list = $have[$ds][$s['interval']] ?? [];
            if ($on || $list) $lanes[$ds][] = ['sched' => $s, 'on' => $on, 'snaps' => $list];
        }
    }
    return ['now' => $now, 'sched' => $sched, 'lanes' => $lanes];
}

// What each snapshot of $ds captured, as rows for a chart: a snapshot holds the changes made
// between the previous snapshot (of any interval) and itself, so its bar runs from the one to
// the other, with the data written in that window (its `written`). The top row is the live
// dataset: changes since the newest snapshot, not in any snapshot yet. Newest first.
// Time runs left to right on a plain (linear) clock. Null if $ds has no snapshots.
function coverageLayout(string $ds, array $snaps, array $datasets): ?array {
    $list = array_values(array_filter($snaps, fn($sn) => strstr($sn[0], '@', true) === $ds));
    if (!$list) return null;
    usort($list, fn($a, $b) => (int)$a[5] <=> (int)$b[5]);            // by createtxg
    $now = time();
    $live = array_column($datasets, null, 0)[$ds] ?? null;
    $rows = [];
    foreach ($list as $i => $sn) {
        $name = explode('@', $sn[0], 2)[1];
        $iv = snapInterval($sn[0]);
        $rows[] = ['label' => ($iv ?? $name) . ' ' . date('D H:i', (int)$sn[3]), 'title' => $name, 'iv' => $iv ?? 'other',
                   'from' => $i ? (int)$list[$i - 1][3] : null, 'to' => (int)$sn[3], 'written' => (float)$sn[4], 'live' => false];
    }
    $rows[] = ['label' => 'not yet in one', 'title' => 'changes since the newest snapshot', 'iv' => null,
               'from' => (int)end($list)[3], 'to' => $now, 'written' => (float)($live[8] ?? 0), 'live' => true];
    $rows = array_reverse($rows);
    $t1 = $now;
    $t0 = (int)$list[0][3];
    $t0 -= (int)max(1800, ($t1 - $t0) * 0.06);                          // room for the oldest bar's "since created"
    // Each schedule's bars get a solid tint of the dataset's colour, lighter the more frequent,
    // mixed with white in the proportion the cylinder's dither for it uses, so a schedule keeps its
    // lightness everywhere; the legend lists those present, most frequent first.
    $pats = array_column(snapGroupOrder('freq'), 1, 0);
    $legend = [];
    foreach ($rows as &$r) {
        if ($r['iv'] === null) continue;
        $r['pat'] = $pats[$r['iv']] ?? $pats['other'];
        $legend[$r['iv']] = $r['pat'];
    }
    unset($r);
    arsort($legend);
    $x0 = 150; $pw = 520; $top = 24; $rowH = 16;
    $plotBot = $top + count($rows) * $rowH + 4;
    return ['ds' => $ds, 'rgb' => sscanf(dsColour($ds, $datasets), '#%02x%02x%02x'), 'rows' => $rows, 'legend' => $legend,
            't0' => $t0, 't1' => $t1, 'x0' => $x0, 'pw' => $pw, 'top' => $top, 'rowH' => $rowH, 'plotBot' => $plotBot,
            'w' => $x0 + $pw + 8 + 24 * imagefontwidth(2), 'h' => $plotBot + 24, 'now' => intdiv($now, 60)];
}

function coverageX(array $c, int $t): int {
    return (int)round($c['x0'] + $c['pw'] * ($t - $c['t0']) / max(1, $c['t1'] - $c['t0']));
}

function coverageImage(array $c) {
    $im = imagecreatetruecolor($c['w'], $c['h']);
    $bg = imagecolorallocate($im, 0xc0, 0xc0, 0xc0);
    $black = imagecolorallocate($im, 0, 0, 0);
    $white = imagecolorallocate($im, 0xff, 0xff, 0xff);
    $grid = imagecolorallocate($im, 0xc8, 0xc8, 0xc8);
    $fill = imagecolorallocate($im, ...$c['rgb']);
    // The dataset colour mixed with white: $pat/16 white, as patWhite()'s Bayer threshold.
    $tint = fn($pat) => imagecolorallocate($im, ...array_map(fn($v) => (int)round($v + (255 - $v) * $pat / 16), $c['rgb']));
    imagefill($im, 0, 0, $bg);
    $x1 = $c['x0'] + $c['pw'];
    $plotTop = $c['top']; $plotBot = $c['plotBot'];
    imagefilledrectangle($im, $c['x0'], $plotTop, $x1, $plotBot, $white);

    // Gridlines on round times: the first step giving at most ~8 of them.
    $span = $c['t1'] - $c['t0'];
    $step = 30 * 86400;
    foreach ([3600, 3 * 3600, 6 * 3600, 12 * 3600, 86400, 2 * 86400, 7 * 86400] as $s)
        if ($span / $s <= 8) { $step = $s; break; }
    for ($t = (int)ceil($c['t0'] / $step) * $step; $t <= $c['t1']; $t += $step) {
        if ($step === 7 * 86400) $t = strtotime('monday', $t - 86400);   // weeks start on Monday
        $x = coverageX($c, $t);
        if ($x < $c['x0'] || $x > $x1) continue;
        $midnight = date('H:i', $t) === '00:00';
        imageline($im, $x, $plotTop, $x, $plotBot, $midnight ? imagecolorallocate($im, 0x90, 0x90, 0x90) : $grid);
        $label = $step < 86400 && !$midnight ? date('H:i', $t) : date('D j', $t);
        imagestring($im, 2, $x - intdiv(strlen($label) * 6, 2), 6, $label, $black);
    }
    imagestring($im, 2, 4, 6, 'Changes captured', $black);

    foreach ($c['rows'] as $i => $r) {
        $y = $c['top'] + $i * $c['rowH'];
        imagestring($im, 2, 4, $y + 1, $r['label'], $black);
        $a = $r['from'] === null ? $c['x0'] : max($c['x0'], coverageX($c, $r['from']));
        $b = coverageX($c, $r['to']);
        if ($b - $a < 2) $a = $b - 2;
        if ($r['live']) {                                            // not captured yet: hollow
            imagerectangle($im, $a, $y + 3, $b, $y + 12, $fill);
        } else {
            imagefilledrectangle($im, $a, $y + 3, $b, $y + 12, $tint($r['pat']));
            imagerectangle($im, $a, $y + 3, $b, $y + 12, $fill);   // keeps light bars' edges visible
            imageline($im, $b, $y + 1, $b, $y + 14, $black);         // the moment it was taken
        }
        if ($r['from'] === null) {                                   // goes back to the dataset's creation
            imagefilledpolygon($im, [$c['x0'] + 1, $y + 8, $c['x0'] + 7, $y + 3, $c['x0'] + 7, $y + 13], $white);
            imagepolygon($im, [$c['x0'] + 1, $y + 8, $c['x0'] + 7, $y + 3, $c['x0'] + 7, $y + 13], $black);
        }
        $text = ($r['from'] === null ? 'since created' : spanText($r['to'] - $r['from'])) . ', ' . plainSize($r['written']);
        imagestring($im, 2, $x1 + 8, $y + 1, $text, $black);
    }
    imagerectangle($im, $c['x0'], $plotTop, $x1, $plotBot, $black);

    // Legend: one swatch per schedule present, in its tint.
    $lx = $c['x0']; $ly = $plotBot + 6;
    imagestring($im, 2, 4, $ly, 'Shading by schedule:', $black);
    foreach ($c['legend'] as $iv => $pat) {
        imagefilledrectangle($im, $lx, $ly + 1, $lx + 23, $ly + 11, $tint($pat));
        imagerectangle($im, $lx, $ly + 1, $lx + 23, $ly + 11, $black);
        imagestring($im, 2, $lx + 29, $ly, $iv, $black);
        $lx += 29 + strlen($iv) * imagefontwidth(2) + 14;
    }
    return $im;
}


// The page side: the <img> for one dataset's chart, or '' if it has no snapshots.
function coverage(string $ds, array $snaps, array $datasets): string {
    $c = coverageLayout($ds, $snaps, $datasets);
    if (!$c) return '';
    $src = h(url(['png' => 'coverage', 'of' => $ds, 't' => $c['now']]));
    return "<img src=\"$src\" width=\"{$c['w']}\" height=\"{$c['h']}\" border=\"0\" alt=\"What each snapshot of " . h($ds) . " captured\">\n";
}

// Cell with a raw sort key for the client-side sorter.
function td($shown, $key = null, string $align = ''): string {
    $k = $key === null ? '' : ' data-k="' . h($key) . '"';
    return '<td' . $k . ($align ? " align=\"$align\"" : '') . ' nowrap>' . $shown . '</td>';
}

// Data tables: one outline (an outer one-cell table, as in barFrame()), no lines between
// cells, a grey header row and rows striped with shade(). Open with TABLE plus any attributes
// and '>', close with TABLE_END. The sort/filter script re-stripes rows after it moves them.
const TABLE = '<table border="1" cellspacing="0" cellpadding="0"><tr><td>'
            . '<table border="0" cellspacing="0" cellpadding="4" bgcolor="#ffffff"';
const TABLE_END = '</table></td></tr></table>';
// A single boxed cell (the health status, `zpool status` output).
const BOX = '<table border="1" cellspacing="0" cellpadding="4" bgcolor="#ffffff"';

// Background of the $i-th body row (counting from 0).
function shade(int $i): string {
    return $i % 2 ? '#f0f0f0' : '#ffffff';
}

// --- Pool health ---------------------------------------------------------------------------
// ?health=POOL: state, operations in progress (scrub/resilver, RAIDZ expansion, removal,
// trim, initialize), the vdev tree with every physical device drawn as its own cylinder, and
// I/O statistics. All of it comes from `zpool status -j` and `zpool iostat`, plus the base
// system's iostat(8) for each disk's busy %, glabel/geom for models and serials, and
// dmesg.boot for which controller channel (front bay) a disk is on. SMART data needs root,
// so it is not shown.

const RRDTOOL = '/usr/local/bin/rrdtool';
const RRD_DIR = '/var/db/zfs-navigator';            // filled once a minute by collect.php (cron)
const DMESG = '/var/run/dmesg.boot';
// Front bays of the TS-669, left to right, by AHCI channel.
const BAYS = ['ahcich0' => 1, 'ahcich1' => 2, 'ahcich2' => 3, 'ahcich3' => 4, 'ahcich4' => 5, 'ahcich5' => 6];
const REFRESH = [0, 60, 300];                     // ?every=N: reload the health page every N seconds
const RANGES = ['hour' => 3600, 'day' => 86400, 'week' => 7 * 86400, 'month' => 31 * 86400, 'year' => 366 * 86400];

function poolStatus(string $pool): ?array {
    [$rc, $out] = run(ZPOOL, ['status', '-j', '--json-int', '-p', '-t', '-i', '-s', $pool]);
    if ($rc !== 0) return null;
    $j = json_decode(implode("\n", $out), true, 64, JSON_BIGINT_AS_STRING);
    return $j['pools'][$pool] ?? null;
}

// The status/action/see/errors paragraphs of plain `zpool status -v`, which the JSON leaves out.
function statusText(string $pool): array {
    [, $out] = run(ZPOOL, ['status', '-v', $pool]);
    $sec = [];
    $key = null;
    foreach ($out as $l) {
        if (preg_match('/^ *(status|action|see|errors): ?(.*)$/', $l, $m)) $sec[$key = $m[1]] = $m[2];
        elseif ($key !== null && ($l === '' || $l[0] === "\t" || $l[0] === ' ')) $sec[$key] .= "\n" . trim($l);
        else $key = null;
    }
    return array_map('trim', $sec);
}

// Physical disks by provider name (ada0…): model, serial, size, rpm, controller channel, bay.
function diskInfo(): array {
    [, $out] = run('/sbin/geom', ['disk', 'list']);
    $disks = [];
    $cur = null;
    foreach ($out as $l) {
        if (preg_match('/^Geom name: (\S+)/', $l, $m)) { $cur = $m[1]; $disks[$cur] = ['model' => '', 'serial' => '', 'size' => 0, 'rpm' => '', 'at' => '', 'bay' => null]; }
        elseif ($cur && preg_match('/^\s+Mediasize: (\d+)/', $l, $m)) $disks[$cur]['size'] = (float)$m[1];
        elseif ($cur && preg_match('/^\s+descr: (.*)$/', $l, $m)) $disks[$cur]['model'] = trim($m[1]);
        elseif ($cur && preg_match('/^\s+ident: (.*)$/', $l, $m)) $disks[$cur]['serial'] = trim($m[1]) === '(null)' ? '' : trim($m[1]);
        elseif ($cur && preg_match('/^\s+rotationrate: (\S+)/', $l, $m)) $disks[$cur]['rpm'] = $m[1];
    }
    foreach (@file(DMESG) ?: [] as $l)
        if (preg_match('/^(\w+?\d+) at (\w+?\d+) bus/', $l, $m) && isset($disks[$m[1]])) {
            $disks[$m[1]]['at'] = $m[2];
            $disks[$m[1]]['bay'] = BAYS[$m[2]] ?? null;
        }
    return $disks;
}

// GEOM label (diskid/DISK-…, gpt/…) => the disk under it (ada5), so vdev paths map to disks.
function labelDisks(): array {
    $map = [];
    foreach (rows('/sbin/glabel', ['status', '-s']) as $r) {
        $f = preg_split('/\s+/', trim(implode(' ', $r)));
        if (count($f) >= 3) $map[$f[0]] = end($f);
    }
    return $map;
}

function diskOf(string $path, array $labels): string {
    $n = preg_replace('#^/dev/#', '', $path);
    return preg_replace('/(p\d+|s\d+[a-h]?)$/', '', $labels[$n] ?? $n);
}

// The vdev tree as groups: one per top-level vdev (its class, name, state, space and leaves),
// then any cache devices and spares. Leaves under replacing/spare vdevs are flattened, with a note.
function vdevGroups(array $st): array {
    $groups = [];
    $leaves = function (array $v, string $note = '') use (&$leaves): array {
        if (empty($v['vdevs'])) return [$v + ['note' => $note]];
        $out = [];
        $inner = in_array($v['vdev_type'], ['replacing', 'spare'], true) ? $v['vdev_type'] : $note;
        foreach ($v['vdevs'] as $c) $out = array_merge($out, $leaves($c, $inner));
        return $out;
    };
    $root = reset($st['vdevs']);
    foreach ($root['vdevs'] ?? [] as $v)
        $groups[] = ['class' => $v['class'] ?? 'normal', 'vdev' => $v, 'leaves' => $leaves($v)];
    foreach (['l2cache' => 'cache', 'spares' => 'spare'] as $key => $class)
        if (!empty($st[$key]))
            $groups[] = ['class' => $class, 'vdev' => null, 'leaves' => array_values($st[$key])];
    return $groups;
}

function vdevKind(array $g): string {
    $v = $g['vdev'];
    $n = count($g['leaves']);
    if ($v === null) return $g['class'] === 'cache' ? 'cache devices' : 'hot spares';
    if (preg_match('/^raidz(\d)/', $v['name'], $m))
        return "RAIDZ{$m[1]}, $n disks: survives " . ($m[1] == 1 ? '1 failure' : "{$m[1]} failures");
    if (preg_match('/^draid(\d)/', $v['name'], $m)) return "dRAID{$m[1]}, $n disks";
    if ($v['vdev_type'] === 'mirror') return "$n-way mirror: survives " . ($n - 1) . ' failure' . ($n > 2 ? 's' : '');
    return 'single disk: no redundancy';
}

const CLASS_NAMES = ['normal' => 'data', 'special' => 'special (metadata)', 'dedup' => 'dedup table',
                     'log' => 'log (SLOG)', 'cache' => 'cache (L2ARC)', 'spare' => 'spare'];

function stateColour(string $state): string {
    return ['ONLINE' => '#008000', 'DEGRADED' => '#cc9900', 'AVAIL' => '#008080', 'INUSE' => '#cc9900',
            'OFFLINE' => '#606060'][$state] ?? '#ff0000';
}

// How a disk's cylinder is coloured: by state, orange when online but with errors.
function diskLook(array $leaf): string {
    $errs = ($leaf['read_errors'] ?? 0) + ($leaf['write_errors'] ?? 0) + ($leaf['checksum_errors'] ?? 0);
    $s = $leaf['state'] ?? '';
    if ($s === 'ONLINE') return $errs ? 'err' : 'ok';
    if ($s === 'AVAIL') return 'spare';
    if ($s === 'OFFLINE') return 'off';
    if ($s === 'DEGRADED' || $s === 'INUSE') return 'warn';
    return 'bad';
}
const DISK_RGB = ['ok' => [0x00, 0x80, 0x00], 'err' => [0xff, 0x80, 0x00], 'warn' => [0xcc, 0x99, 0x00],
                  'bad' => [0xcc, 0x00, 0x00], 'off' => [0x70, 0x70, 0x70], 'spare' => [0x00, 0x80, 0x80]];

// One disk as a small cylinder drawn into $im with its top-left at ($x0, $y0): 64 px wide,
// $hp px tall (its size against the largest device), the bottom $fill % in its state colour
// (the vdev's allocated share, since ZFS spreads a vdev's data evenly over its disks), the rest
// pale. Shaded and outlined like the big cylinder, a column at a time, so the outline is exact;
// nothing outside the silhouette is touched. Its full height is diskHeight($hp).
const DISK_W = 64;
function diskHeight(int $hp): int { return $hp + 2 * 7 + 4; }
function drawDisk($im, int $x0, int $y0, int $hp, int $fill, string $look): void {
    $rx = 26; $ry = 7; $cx = 32;
    $top = $ry + 1; $bot = $top + $hp;
    $fy = $bot - $hp * $fill / 100;
    $black = imagecolorallocate($im, 0, 0, 0);
    $shade = fn(array $rgb, float $m) => imagecolorallocate($im, ...array_map(
        fn($v) => (int)max(0, min(255, $m <= 1 ? $v * $m : $v + (255 - $v) * ($m - 1))), $rgb));
    $rgb = DISK_RGB[$look];
    $pale = [0xf0, 0xf0, 0xe8];
    $row = fn(float $edge) => (int)ceil($edge - 0.5);
    for ($x = $cx - $rx; $x < $cx + $rx; $x++) {
        $u = ($x + 0.5 - $cx) / $rx;
        $dy = $ry * sqrt(max(0, 1 - $u * $u));
        $t = ($u + 1) / 2;
        $m = 0.6 + 0.55 * exp(-(($t - 0.35) / 0.3) ** 2);
        $y0r = $row($top - $dy); $y1 = $row($top + $dy); $yf = $row($fy + $dy); $yb = $row($bot + $dy) - 1;
        $X = $x0 + $x;
        imageline($im, $X, $y0 + $y0r, $X, $y0 + $y1 - 1, $shade($fill >= 100 ? $rgb : $pale, 0.9));   // lid
        if ($yf > $y1) imageline($im, $X, $y0 + $y1, $X, $y0 + $yf - 1, $shade($pale, $m));            // free
        if ($yb >= $yf) imageline($im, $X, $y0 + max($yf, $y1), $X, $y0 + $yb, $shade($rgb, $m));     // allocated
        imagesetpixel($im, $X, $y0 + $y0r, $black);
        imagesetpixel($im, $X, $y0 + $y1, $black);
        if ($fill > 0 && $fill < 100) imagesetpixel($im, $X, $y0 + $yf, $black);
        imagesetpixel($im, $X, $y0 + $yb, $black);
        if ($x === $cx - $rx || $x === $cx + $rx - 1) imageline($im, $X, $y0 + $y0r, $X, $y0 + $yb, $black);
    }
}

// --- Devices diagram ---------------------------------------------------------------------
// The pool's vdev tree as one PNG: the pool at the top, a branch per vdev class (data,
// special, dedup, log, cache, spares) and under each class its vdevs, each a frame holding its
// devices as cylinders with their details beneath. Any class or vdev type ZFS reports gets its
// branch, so adding a log, cache or special vdev to the pool just widens the tree. Drawn with
// GD like the space cylinder but drawn on each request (?png=devices&pool=P&t=MINUTE), since
// its busy % changes every minute, with an image map giving each device and vdev a tooltip.

const CLASS_ORDER = ['normal', 'special', 'dedup', 'log', 'cache', 'spare'];
const CLASS_TITLES = ['normal' => 'Data', 'special' => 'Special (metadata)', 'dedup' => 'Dedup table',
                      'log' => 'Log (SLOG)', 'cache' => 'Cache (L2ARC)', 'spare' => 'Spares'];

// Status, vdev groups (each leaf annotated, with its newest minute of I/O) and the disks
// slower than their vdev siblings: over 1.5x their median busy time per MiB moved, and over
// half busy. (Latency alone would mislead: ZFS merges reads differently per disk, and a bigger
// request takes longer.)
function poolModel(string $pool): ?array {
    $st = poolStatus($pool);
    if (!$st) return null;
    $groups = annotateLeaves(vdevGroups($st));
    $slow = [];
    foreach ($groups as &$g) {
        $cost = [];
        foreach ($g['leaves'] as &$l) {
            $l['last'] = $l['rrd'] ? diskRecent($l['rrd']) : null;
            $mib = $l['last'] ? (($l['last']['rbw'] ?? 0) + ($l['last']['wbw'] ?? 0)) / 1048576 : 0;
            if ($mib > 1 && isset($l['last']['busy'])) $cost[$l['name']] = $l['last']['busy'] / $mib;
        }
        unset($l);
        $sorted = array_values($cost);
        sort($sorted);
        foreach ($cost as $name => $c)
            if (count($cost) > 2 && $c > 1.5 * $sorted[intdiv(count($sorted), 2)]) $slow[$name] = true;
    }
    unset($g);
    // Groups in class order (data first), keeping ZFS's order within a class.
    usort($groups, fn($a, $b) => array_search($a['class'], CLASS_ORDER) <=> array_search($b['class'], CLASS_ORDER));
    return ['st' => $st, 'groups' => $groups, 'slow' => $slow];
}

function rgbOf(string $hex): array { return array_map('hexdec', str_split(ltrim($hex, '#'), 2)); }
function errText(array $v): string { return ($v['read_errors'] ?? 0) . '/' . ($v['write_errors'] ?? 0) . '/' . ($v['checksum_errors'] ?? 0); }

const DG_COL = 128, DG_PAD = 8, DG_GAP = 16, DG_CGAP = 32, DG_MARGIN = 10;

// Every position and string the picture needs (so it doubles as the cache key). Text lines
// are [text, font, colour, bold]; widths come from GD's fixed-width built-in fonts.
function devicesLayout(string $pool, array $m): array {
    $st = $m['st'];
    $root = reset($st['vdevs']);
    $tw = fn(string $s, int $f) => strlen($s) * imagefontwidth($f);
    $th = fn(array $lines) => array_sum(array_map(fn($l) => imagefontheight($l[1]) + 2, $lines));
    $black = '#000000'; $grey = '#404040';
    $maxSize = max(1, ...array_merge(...array_map(fn($g) => array_column($g['leaves'], 'size'), $m['groups'])));

    // Each vdev's frame: header lines and device columns.
    $frames = [];
    foreach ($m['groups'] as $g) {
        $v = $g['vdev'];
        $head = [[$v['name'] ?? ($g['class'] === 'cache' ? 'cache' : 'spares'), 5, $black, true], [vdevKind($g), 2, $grey, false]];
        if ($v) {
            $head[] = [$v['state'] . '  errors ' . errText($v), 3, stateColour($v['state']), false];
            if (!empty($v['total_space']))
                $head[] = [plainSize($v['alloc_space']) . ' of ' . plainSize($v['total_space']) . ' allocated', 2, $grey, false];
        }
        $fill = $v && !empty($v['total_space']) ? $v['alloc_space'] / $v['total_space']
              : (!empty($g['leaves'][0]['total_space']) ? ($g['leaves'][0]['alloc_space'] ?? 0) / $g['leaves'][0]['total_space'] : 0);
        $cols = [];
        foreach ($g['leaves'] as $l) {
            $i = $l['info'];
            $lines = [[trim(($i && $i['bay'] ? 'Bay ' . $i['bay'] . '  ' : ($i['at'] ?? '') . '  ') . $l['disk']), 3, $black, true]];
            if ($i) {
                $lines[] = [$i['model'], 2, $grey, false];
                $lines[] = [$i['serial'] !== '' ? $i['serial'] : 'no serial', 2, $grey, false];
                $lines[] = [plainSize($l['size']) . ($i['rpm'] === '0' ? ', SSD' : (isDigits($i['rpm']) ? ", {$i['rpm']} rpm" : '')), 2, $grey, false];
            } else {
                $lines[] = [$l['name'], 2, $grey, false];
            }
            $lines[] = [($l['state'] ?? '?') . (($l['note'] ?? '') !== '' ? " ({$l['note']})" : ''), 3, stateColour($l['state'] ?? ''), false];
            $lines[] = ['errors ' . errText($l), 2, $grey, false];
            if (!empty($l['slow_ios'])) $lines[] = [(int)$l['slow_ios'] . ' slow I/Os', 2, '#cc0000', false];
            if (!empty($l['self_healed'])) $lines[] = ['self-healed ' . plainSize($l['self_healed']), 2, $grey, false];
            if (($l['trim_state'] ?? '') !== '' && $l['trim_state'] !== 'UNTRIMMED') $lines[] = ['trim: ' . strtolower($l['trim_state']), 2, $grey, false];
            $busy = $l['last']['busy'] ?? null;
            $cols[] = ['hp' => (int)max(24, round(110 * $l['size'] / $maxSize)), 'fill' => (int)round(100 * $fill),
                       'look' => diskLook($l), 'lines' => $lines, 'busy' => $busy === null ? null : (int)round($busy),
                       'slow' => isset($m['slow'][$l['name']]),
                       'title' => $l['name'] . ($i ? " = {$l['disk']}, {$i['model']}" . ($i['serial'] !== '' ? ", serial {$i['serial']}" : '') : '')];
        }
        // Columns are DG_COL wide, or wider if a device's text needs it (long SSD model names).
        $colW = max(DG_COL, ...array_map(fn($c) => max(array_map(fn($t) => $tw($t[0], $t[1]), $c['lines'])) + 10, $cols));
        $w = max(count($cols) * $colW, max(array_map(fn($t) => $tw($t[0], $t[1]), $head)) + 2 * DG_PAD);
        $frames[] = ['class' => $g['class'], 'head' => $head, 'cols' => $cols, 'w' => $w, 'colW' => $colW,
                     'title' => ($v['name'] ?? $g['class']) . ': ' . vdevKind($g)];
    }

    // Shared heights, so every frame lines up.
    $headH = max(array_map(fn($f) => $th($f['head']), $frames) ?: [0]);
    $cylH = max(array_map(fn($c) => diskHeight($c['hp']), array_merge(...array_column($frames, 'cols'))) ?: [0]);
    $textH = max(array_map(fn($c) => $th($c['lines']), array_merge(...array_column($frames, 'cols'))) ?: [0]) + 16;  // + busy row
    $frameH = DG_PAD + $headH + 6 + $cylH + 6 + $textH + DG_PAD;

    // The tree's levels.
    $rootLines = [[$pool, 5, $black, true], [$st['state'] . '  errors ' . errText($root), 3, stateColour($st['state']), false]];
    $rootH = $th($rootLines) + 2 * DG_PAD;
    $rootW = max(array_map(fn($t) => $tw($t[0], $t[1]), $rootLines)) + 4 * DG_PAD;
    $bus1 = DG_MARGIN + $rootH + 14;
    $classTop = $bus1 + 14;
    $classH = imagefontheight(3) + 2 * 5;
    $bus2 = $classTop + $classH + 12;
    $frameTop = $bus2 + 12;

    // Classes left to right, their frames side by side under them.
    $x = DG_MARGIN;
    $classes = [];
    foreach ($frames as &$f) {
        if (!$classes || end($classes)['class'] !== $f['class']) {
            if ($classes) $x += DG_CGAP - DG_GAP;
            $classes[] = ['class' => $f['class'], 'x0' => $x, 'centres' => []];
        }
        $f['x'] = $x;
        $f['y'] = $frameTop;
        $f['h'] = $frameH;
        $f['cx'] = $x + intdiv($f['w'], 2);
        $classes[count($classes) - 1]['centres'][] = $f['cx'];
        $classes[count($classes) - 1]['x1'] = $x + $f['w'];
        $x += $f['w'] + DG_GAP;
    }
    unset($f);
    foreach ($classes as &$c) {
        $c['label'] = CLASS_TITLES[$c['class']] ?? ucfirst($c['class']);
        $c['cx'] = intdiv($c['x0'] + $c['x1'], 2);
        $c['w'] = $tw($c['label'], 3) + 16;
    }
    unset($c);
    $W = max($x - DG_GAP + DG_MARGIN, $rootW + 2 * DG_MARGIN);
    $first = $classes[0]['cx'] ?? intdiv($W, 2);
    $last = end($classes)['cx'] ?? $first;
    $rootCx = max(DG_MARGIN + intdiv($rootW, 2), intdiv($first + $last, 2));

    return ['w' => $W, 'h' => $frameTop + $frameH + DG_MARGIN, 'root' => ['cx' => $rootCx, 'y' => DG_MARGIN, 'w' => $rootW, 'h' => $rootH, 'lines' => $rootLines],
            'bus1' => $bus1, 'bus2' => $bus2, 'classTop' => $classTop, 'classH' => $classH,
            'classes' => $classes, 'frames' => $frames, 'headH' => $headH, 'cylH' => $cylH];
}

function devicesImage(array $L) {
    $im = imagecreatetruecolor($L['w'], $L['h']);
    $col = fn(string $hex) => imagecolorallocate($im, ...rgbOf($hex));
    imagefill($im, 0, 0, $col('#c0c0c0'));
    $black = $col('#000000');
    $text = function (array $lines, int $cx, int $y, ?int $x0 = null) use ($im, $col) {   // centred unless $x0
        foreach ($lines as [$s, $font, $hex, $bold]) {
            $x = $x0 ?? $cx - intdiv(strlen($s) * imagefontwidth($font), 2);
            imagestring($im, $font, $x, $y, $s, $col($hex));
            if ($bold) imagestring($im, $font, $x + 1, $y, $s, $col($hex));
            $y += imagefontheight($font) + 2;
        }
        return $y;
    };
    $box = function (int $x0, int $y0, int $x1, int $y1, string $fill) use ($im, $col, $black) {
        imagefilledrectangle($im, $x0 + 2, $y0 + 2, $x1 + 2, $y1 + 2, $col('#808080'));   // drop shadow
        imagefilledrectangle($im, $x0, $y0, $x1, $y1, $col($fill));
        imagerectangle($im, $x0, $y0, $x1, $y1, $black);
    };

    // Tree lines: root down to the class bus, each class down to its frames' bus.
    $r = $L['root'];
    $cx = array_column($L['classes'], 'cx');
    imageline($im, $r['cx'], $r['y'] + $r['h'], $r['cx'], $L['bus1'], $black);
    imageline($im, min([...$cx, $r['cx']]), $L['bus1'], max([...$cx, $r['cx']]), $L['bus1'], $black);
    foreach ($L['classes'] as $c) {
        imageline($im, $c['cx'], $L['bus1'], $c['cx'], $L['classTop'], $black);
        $bot = $L['classTop'] + $L['classH'];
        imageline($im, $c['cx'], $bot, $c['cx'], $L['bus2'], $black);
        imageline($im, min([...$c['centres'], $c['cx']]), $L['bus2'], max([...$c['centres'], $c['cx']]), $L['bus2'], $black);
        foreach ($c['centres'] as $fx) imageline($im, $fx, $L['bus2'], $fx, $L['bus2'] + 12, $black);
    }

    // Root and class boxes.
    $box($r['cx'] - intdiv($r['w'], 2), $r['y'], $r['cx'] + intdiv($r['w'], 2), $r['y'] + $r['h'], '#e0e0e0');
    $text($r['lines'], $r['cx'], $r['y'] + DG_PAD);
    foreach ($L['classes'] as $c) {
        $box($c['cx'] - intdiv($c['w'], 2), $L['classTop'], $c['cx'] + intdiv($c['w'], 2), $L['classTop'] + $L['classH'], '#ffffe0');
        $text([[$c['label'], 3, '#000000', true]], $c['cx'], $L['classTop'] + 5);
    }

    // Vdev frames: header band, then each device's cylinder (bottoms aligned), details and busy meter.
    foreach ($L['frames'] as $f) {
        $x1 = $f['x'] + $f['w'];
        $box($f['x'], $f['y'], $x1, $f['y'] + $f['h'], '#ffffff');
        imagefilledrectangle($im, $f['x'] + 1, $f['y'] + 1, $x1 - 1, $f['y'] + DG_PAD + $L['headH'], $col('#eeeeee'));
        imageline($im, $f['x'], $f['y'] + DG_PAD + $L['headH'] + 1, $x1, $f['y'] + DG_PAD + $L['headH'] + 1, $col('#a0a0a0'));
        $text($f['head'], $f['cx'], $f['y'] + DG_PAD - 2);
        $colsX = $f['cx'] - intdiv(count($f['cols']) * $f['colW'], 2);
        $cylTop = $f['y'] + DG_PAD + $L['headH'] + 6;
        foreach ($f['cols'] as $k => $c) {
            $ccx = $colsX + $k * $f['colW'] + intdiv($f['colW'], 2);
            drawDisk($im, $ccx - intdiv(DISK_W, 2), $cylTop + $L['cylH'] - diskHeight($c['hp']), $c['hp'], $c['fill'], $c['look']);
            $text($c['lines'], $ccx, $cylTop + $L['cylH'] + 6);
            $y = $f['y'] + $f['h'] - DG_PAD - 10;                          // busy meters line up at the foot
            if ($c['slow']) imagefilledrectangle($im, $ccx - intdiv($f['colW'], 2) + 3, $y - 2, $ccx + intdiv($f['colW'], 2) - 3, $y + 11, $col('#ffc0c0'));
            if ($c['busy'] === null) { $text([['busy -', 2, '#404040', false]], $ccx, $y); continue; }
            $label = $c['busy'] . '%';
            $bx = $ccx - intdiv(60 + 4 + strlen($label) * 6, 2);
            imagefilledrectangle($im, $bx, $y, $bx + 59, $y + 8, $col('#ffffff'));
            if ($c['busy'] > 0) imagefilledrectangle($im, $bx, $y, $bx + (int)round(59 * min(100, $c['busy']) / 100), $y + 8, $col('#000080'));
            imagerectangle($im, $bx, $y, $bx + 59, $y + 8, $black);
            imagestring($im, 2, $bx + 64, $y - 3, $label, $black);
        }
    }
    return $im;
}

// The page side: the <img> (?png=devices, a new URL each minute), its image map and the key.
function devicesDiagram(string $pool, array $m): string {
    $L = devicesLayout($pool, $m);
    $areas = '';
    foreach ($L['frames'] as $f) {
        $colsX = $f['cx'] - intdiv(count($f['cols']) * $f['colW'], 2);
        foreach ($f['cols'] as $k => $c) {
            $x0 = $colsX + $k * $f['colW'];
            $areas .= '<area shape="rect" coords="' . "$x0,{$f['y']}," . ($x0 + $f['colW']) . ',' . ($f['y'] + $f['h']) . '" nohref title="' . h($c['title']) . '" alt="' . h($c['title']) . "\">\n";
        }
        $areas .= '<area shape="rect" coords="' . "{$f['x']},{$f['y']}," . ($f['x'] + $f['w']) . ',' . ($f['y'] + $f['h']) . '" nohref title="' . h($f['title']) . '" alt="' . h($f['title']) . "\">\n";
    }
    $src = h(url(['png' => 'devices', 'pool' => $pool, 't' => intdiv(time(), 60)]));
    return "<img src=\"$src\" width=\"{$L['w']}\" height=\"{$L['h']}\" border=\"0\" usemap=\"#devices\" alt=\"Devices of " . h($pool) . "\">\n"
         . "<map name=\"devices\">\n$areas</map>\n";
}

// --- I/O history (RRDtool) ---
// collect.php runs each minute and fills RRD_DIR: disk-<serial>.rrd from each disk's running
// totals (iostat -I, stored as DERIVE, so RRDtool hands back per-second rates covering every
// minute), pool-<pool>.rrd from a 50-second `zpool iostat` sample (no running totals there).
// The page draws them with `rrdtool graph` (?png=rrd&pool=P&g=GRAPH&r=RANGE) and takes each
// disk's newest minute for its busy meter.

function poolRrd(string $pool): string { return RRD_DIR . '/pool-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $pool) . '.rrd'; }
function diskRrd(array $leaf): string {
    $id = $leaf['info']['serial'] ?? '' ?: $leaf['disk'];
    return RRD_DIR . '/disk-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $id) . '.rrd';
}

// A disk's newest complete minute as rates: busy %, bytes/s read and written. Null when its
// RRD is missing or has nothing from the last 3 minutes.
function diskRecent(string $file): ?array {
    if (!is_file($file)) return null;
    [$rc, $out] = run(RRDTOOL, ['fetch', $file, 'AVERAGE', '--start', '-300', '--end', 'now']);
    if ($rc || !$out) return null;
    $names = preg_split('/\s+/', trim($out[0]));
    foreach (array_reverse($out) as $l) {
        if (!preg_match('/^(\d+):\s*(.*)$/', $l, $m) || $m[1] < time() - 180) continue;
        $vals = preg_split('/\s+/', trim($m[2]));
        $v = count($vals) === count($names) ? array_combine($names, $vals) : null;   // PHP 8 throws on a mismatch
        if (!$v || !is_numeric($v['busyms'] ?? null) || is_nan((float)$v['busyms'])) continue;
        return ['busy' => min(100, $v['busyms'] / 10), 'rbw' => (float)$v['rbytes'], 'wbw' => (float)$v['wbytes']];
    }
    return null;
}

// The pool's leaves (from poolLeaves) with their disk, info, RRD file and latest sample.
function annotateLeaves(array $groups): array {
    $labels = labelDisks();
    $info = diskInfo();
    foreach ($groups as &$g)
        foreach ($g['leaves'] as &$l) {
            $l['disk'] = diskOf($l['path'] ?? $l['name'], $labels);
            $l['info'] = $info[$l['disk']] ?? null;
            $l['size'] = (float)($l['phys_space'] ?? $l['info']['size'] ?? 0);
            $l['rrd'] = $l['info'] ? diskRrd($l) : null;
            $l['label'] = ($l['info']['bay'] ?? null ? 'Bay ' . $l['info']['bay'] . ' ' : '') . $l['disk'];
        }
    return $groups;
}

// Pool operations, shaded behind every graph while they run (recorded by collect.php as 1/0).
const OP_SHADES = ['scrub' => ['Scrub', '#FFF0A0'], 'resilver' => ['Resilver', '#FFC8C8'], 'expand' => ['RAIDZ expansion', '#C8DCFF'],
                   'trim' => ['Trim', '#CCF0C4'], 'init' => ['Initialize', '#E6D4F2'], 'removal' => ['Device removal', '#F2DCC0']];

// Which operations ran at some point in the last $secs, so only those get a legend entry.
function opsInRange(string $pool, int $secs): array {
    static $memo = [];
    if (isset($memo["$pool/$secs"])) return $memo["$pool/$secs"];
    $file = poolRrd($pool);
    $found = [];
    [$rc, $out] = is_file($file) ? run(RRDTOOL, ['fetch', $file, 'MAX', '--start', "-$secs", '--end', 'now']) : [1, []];
    if (!$rc && $out) {
        $names = preg_split('/\s+/', trim($out[0]));
        foreach ($out as $l)
            if (preg_match('/^\d+:\s*(.*)$/', $l, $m))
                foreach (count($vals = preg_split('/\s+/', trim($m[1]))) === count($names) ? array_combine($names, $vals) : [] as $ds => $v)
                    if (isset(OP_SHADES[$ds]) && is_numeric($v) && $v > 0) $found[$ds] = true;
    }
    return $memo["$pool/$secs"] = array_keys(array_intersect_key(OP_SHADES, $found));
}

// Graphs in their two groups on the page: the pool's own, then one line per disk.
const POOL_GRAPHS = ['space' => 'Space (raw)', 'bw' => 'Bandwidth', 'ops' => 'Operations', 'lat' => 'Disk latency'];
const DISK_GRAPHS = ['dbusy' => 'Busy', 'dbw' => 'Bandwidth', 'dops' => 'Operations', 'dlat' => 'Average latency'];
const GRAPHS = POOL_GRAPHS + DISK_GRAPHS;

// `rrdtool graph` arguments for one graph, or null if its data isn't there. Pool graphs draw
// reads and writes as two lines; per-disk graphs are one line per disk in its bay order.
function graphArgs(string $pool, string $g, int $secs, array $leaves): ?array {
    global $BASE;
    $esc = fn(string $s) => str_replace(':', '\:', $s);
    $B = $BASE === 1024 ? 'iB' : 'B';                 // rrdtool's prefix (k, M, G…) + this
    $args = ['graph', '-', '--imgformat', 'PNG', '--start', "-$secs", '--end', 'now', '--width', '720', '--height', '200',
             '--title', $esc(GRAPHS[$g] . (isset(DISK_GRAPHS[$g]) ? ', per disk' : " of $pool")), '--base', (string)$BASE,
             '--color', 'BACK#C0C0C0', '--color', 'CANVAS#FFFFFF', '--color', 'SHADEA#FFFFFF', '--color', 'SHADEB#808080',
             '--color', 'FONT#000000', '--color', 'FRAME#000000', '--color', 'ARROW#000000', '--color', 'AXIS#000000',
             '--color', 'GRID#D8D8D8', '--color', 'MGRID#A0A0A0',
             '--font', 'DEFAULT:7:DejaVu Sans', '--font', 'LEGEND:7:DejaVu Sans Mono', '--font', 'TITLE:9:DejaVu Sans:Bold'];
    $poolFile = poolRrd($pool);
    $f = str_replace(':', '\:', $poolFile);
    // Operation shading: drawn first, so it sits behind everything; an INF-high area fills the
    // whole height wherever the operation's 1/0 is set.
    $ops = opsInRange($pool, $secs);
    foreach ($ops as $k => $op)
        array_push($args, "DEF:op$op=$f:$op:MAX", "CDEF:sh$op=op$op,0,GT,INF,UNKN,IF",
                   "AREA:sh$op" . OP_SHADES[$op][1] . ':' . $esc(OP_SHADES[$op][0]) . ($k === array_key_last($ops) ? '\l' : ''));
    $line = function (string $vname, string $col, string $label, string $fmt) {   // its avg/max/now legend
        return ["VDEF:{$vname}avg=$vname,AVERAGE", "VDEF:{$vname}max=$vname,MAXIMUM", "VDEF:{$vname}last=$vname,LAST",
                "GPRINT:{$vname}avg:avg $fmt", "GPRINT:{$vname}max:max $fmt", "GPRINT:{$vname}last:now $fmt\\l"];
    };
    $readWrite = function (string $r, string $w, string $unit, string $fmt) use ($f, $line) {   // two lines, both positive
        return ["DEF:r=$f:$r:AVERAGE", "DEF:w=$f:$w:AVERAGE", '--lower-limit', '0',
                'LINE1:r#00A000:Read ', ...$line('r', '', '', $fmt), 'LINE1:w#0000C0:Write', ...$line('w', '', '', $fmt),
                '--vertical-label', $unit];
    };
    if ($g === 'space' || $g === 'bw' || $g === 'ops' || $g === 'lat') {
        if (!is_file($poolFile)) return null;
        return array_merge($args, match ($g) {
            'space' => ["DEF:a=$f:alloc:AVERAGE", "DEF:fr=$f:free:AVERAGE", '--lower-limit', '0', '--vertical-label', 'bytes',
                        'AREA:a#000080:Allocated', ...$line('a', '', '', "%6.2lf %s$B"), 'STACK:fr#E0E0D080:Free     ', ...$line('fr', '', '', "%6.2lf %s$B")],
            'bw'  => $readWrite('rbw', 'wbw', 'bytes/s', "%6.1lf %s$B/s"),
            'ops' => array_merge($readWrite('rops', 'wops', 'ops/s', '%6.0lf %s'), ['--base', '1000']),
            'lat' => ["DEF:r=$f:rlat:AVERAGE", "DEF:w=$f:wlat:AVERAGE", '--lower-limit', '0', '--vertical-label', 'ms', '--base', '1000',
                      'LINE1:r#C00000:Read ', ...$line('r', '', '', '%6.1lf ms'), 'LINE1:w#0000C0:Write', ...$line('w', '', '', '%6.1lf ms')],
        });
    }
    // Disks: rates from the DERIVE totals. Busy is busy ms per second / 10; latency is service
    // ms per request, over reads and writes together (iostat -I has no split).
    if (!isset(DISK_GRAPHS[$g])) return null;
    $out = ['--lower-limit', '0', '--vertical-label', ['dbusy' => '%', 'dbw' => 'bytes/s', 'dops' => 'ops/s', 'dlat' => 'ms'][$g]];
    if ($g === 'dbusy') array_push($out, '--upper-limit', '100', '--rigid');
    if ($g !== 'dbw') array_push($out, '--base', '1000');
    $fmt = ['dbusy' => '%5.1lf%%', 'dbw' => "%6.1lf %s$B/s", 'dops' => '%6.0lf', 'dlat' => '%6.1lf ms'][$g];
    $width = max(array_map(fn($l) => strlen($l['label']), $leaves) ?: [1]);
    $n = 0;
    foreach ($leaves as $i => $l) {
        if (!$l['rrd'] || !is_file($l['rrd'])) continue;
        $file = str_replace(':', '\:', $l['rrd']);
        array_push($out, ...match ($g) {
            'dbusy' => ["DEF:b$i=$file:busyms:AVERAGE", "CDEF:d$i=b$i,10,/,100,MIN"],
            'dbw'   => ["DEF:r$i=$file:rbytes:AVERAGE", "DEF:w$i=$file:wbytes:AVERAGE", "CDEF:d$i=r$i,w$i,+"],
            'dops'  => ["DEF:r$i=$file:rops:AVERAGE", "DEF:w$i=$file:wops:AVERAGE", "CDEF:d$i=r$i,w$i,+"],
            'dlat'  => ["DEF:s$i=$file:svcms:AVERAGE", "DEF:r$i=$file:rops:AVERAGE", "DEF:w$i=$file:wops:AVERAGE",
                        "CDEF:o$i=r$i,w$i,+", "CDEF:d$i=s$i,o$i,0,EQ,UNKN,o$i,IF,/"],
        });
        $out[] = "LINE1:d$i" . DS_COLORS[$n++ % count(DS_COLORS)] . ':' . $esc(str_pad($l['label'], $width));
        array_push($out, ...$line("d$i", '', '', $fmt));
    }
    return $n ? array_merge($args, $out) : null;
}

// A plain meter (no warning colours: a busy disk isn't a problem).
function meter(float $frac, string $col = '#000080', int $w = 60): string {
    $pct = (int)max(0, min(100, round(100 * $frac)));
    $fill = $pct > 0 ? "<td width=\"$pct%\" bgcolor=\"$col\"><img width=\"1\" height=\"8\" alt=\"\"></td>" : '';
    $rest = $pct < 100 ? '<td bgcolor="#ffffff"><img width="1" height="8" alt=""></td>' : '';
    return barFrame($fill . $rest, $w);
}

function rate($b): string { return is_numeric($b) ? size($b) . '/s' : '-'; }
function hms(float $s): string {
    $s = (int)max(0, round($s));
    return ($s >= 86400 ? intdiv($s, 86400) . 'd ' : '') . sprintf('%d:%02d:%02d', intdiv($s, 3600) % 24, intdiv($s, 60) % 60, $s % 60);
}

// Operations, running ones first: title, fraction done (null when not running or unknown),
// fraction scanned (scrub/resilver), lines of detail.
function poolOperations(array $st): array {
    $now = time();
    $ops = [];
    $add = function (string $title, ?float $frac, array $lines, bool $running, ?float $seen = null) use (&$ops) {
        $ops[] = ['title' => $title, 'frac' => $frac, 'lines' => $lines, 'running' => $running, 'seen' => $seen];
    };
    if ($s = $st['scan_stats'] ?? null) {
        $what = ['SCRUB' => 'Scrub', 'RESILVER' => 'Resilver', 'ERRORSCRUB' => 'Error scrub'][$s['function']] ?? ucfirst(strtolower($s['function']));
        $total = (float)$s['to_examine'];
        if ($s['state'] === 'SCANNING') {
            $paused = !empty($s['scrub_pause']);
            $elapsed = max(1, $now - $s['pass_start'] - ($s['scrub_spent_paused'] ?? 0));
            $issueRate = $s['issued'] / $elapsed;
            $scanRate = $s['bytes_per_scan'] / $elapsed;
            $left = $issueRate > 0 ? ($total - $s['issued']) / $issueRate : null;
            $lines = ['Started ' . when($s['start_time']) . ', ' . hms($now - $s['start_time']) . ' ago.',
                      'Scanned ' . size($s['examined']) . ' of ' . size($total) . ($paused ? '' : ' at ' . rate($scanRate))
                      . '; verified (issued) ' . size($s['issued']) . ($paused ? '' : ' at ' . rate($issueRate)) . '.',
                      ($s['function'] === 'RESILVER' ? 'Resilvered ' : 'Repaired ') . size($s['processed']) . ', '
                      . (int)$s['errors'] . ' errors so far.'];
            if ($paused) $lines[] = '<b>Paused</b> since ' . when($s['scrub_pause']) . '.';
            elseif ($left !== null) $lines[] = 'About <b>' . hms($left) . '</b> to go: done around ' . date('D H:i', (int)($now + $left)) . '.';
            $add("$what in progress", $total > 0 ? $s['issued'] / $total : null, $lines, true, $total > 0 ? $s['examined'] / $total : null);
        } else {
            $verb = $s['state'] === 'CANCELED' ? 'canceled' : 'finished';
            $add("Last " . strtolower($what), null, [ucfirst($verb) . ' ' . when($s['end_time']) . ' after ' . hms($s['end_time'] - $s['start_time'])
                      . ': ' . ($s['function'] === 'RESILVER' ? 'resilvered ' : 'repaired ') . size($s['processed'])
                      . ', ' . (int)$s['errors'] . ' errors.'], false);
        }
    }
    if ($e = $st['raidz_expand_stats'] ?? null) {
        $name = h($e['name'] ?? 'raidz');
        if ($e['state'] === 'EXPANDING') {
            $elapsed = max(1, $now - $e['start_time']);
            $r = $e['reflowed'] / $elapsed;
            $left = $r > 0 ? ($e['to_reflow'] - $e['reflowed']) / $r : null;
            $lines = ['Started ' . when($e['start_time']) . '. Copied ' . size($e['reflowed']) . ' of ' . size($e['to_reflow']) . ' at ' . rate($r) . '.'];
            if (!empty($e['waiting_for_resilver'])) $lines[] = 'Waiting for a resilver to finish.';
            elseif ($left !== null) $lines[] = 'About <b>' . hms($left) . '</b> to go.';
            $add("Expansion of $name in progress", $e['to_reflow'] > 0 ? $e['reflowed'] / $e['to_reflow'] : null, $lines, true);
        } else {
            $add("Last expansion of $name", null, ['Finished ' . when($e['end_time']) . ' after ' . hms($e['end_time'] - $e['start_time'])
                      . ': copied ' . size($e['reflowed']) . '.'], false);
        }
    }
    if ($r = $st['removal_stats'] ?? null) {
        $done = ($r['state'] ?? '') !== 'IN_PROGRESS' && ($r['state'] ?? '') !== 'SCANNING';
        $copied = (float)($r['copied'] ?? 0); $to = (float)($r['to_copy'] ?? 0);
        $add($done ? 'Last device removal' : 'Device removal in progress', $done || !$to ? null : $copied / $to,
             ['Copied ' . size($copied) . ' of ' . size($to) . (isset($r['start_time']) ? ', started ' . when($r['start_time']) : '') . '.'], !$done);
    }
    if (!empty($st['checkpoint_stats'])) $add('Checkpoint', null, ['The pool has a checkpoint: space it holds is not freed until it is discarded.'], false);
    // Per-device trim and initialize.
    $walk = function (array $v) use (&$walk, $add) {
        foreach (['init' => ['Initializing', 'initialized', 'to_initialize'], 'trim' => ['Trimming', 'trimmed', 'to_trim']] as $k => [$verb, $done, $est])
            if (in_array($v["{$k}_state"] ?? '', ['ACTIVE', 'SUSPENDED'], true)) {
                $frac = isset($v[$done], $v[$est]) && $v[$est] > 0 ? $v[$done] / $v[$est] : null;
                $add("$verb " . h($v['name']) .($v["{$k}_state"] === 'SUSPENDED' ? ' (suspended)' : ''), $frac,
                     isset($v[$done]) ? ['Done ' . size($v[$done]) . (isset($v[$est]) ? ' of ' . size($v[$est]) : '') . '.'] : [], true);
            }
        foreach ($v['vdevs'] ?? [] as $c) $walk($c);
    };
    foreach ($st['vdevs'] as $v) $walk($v);
    usort($ops, fn($a, $b) => $b['running'] <=> $a['running']);
    return $ops;
}

// A progress bar: done (dark) over scanned-but-not-yet-verified (light), with the % beside it.
function progress(float $done, ?float $seen = null): string {
    $d = (int)round(1000 * max(0, min(1, $done)));
    $s = (int)round(1000 * max(0, min(1, $seen ?? $done))) - $d;
    $cell = fn(int $w, string $c) => $w > 0 ? "<td width=\"" . ($w / 10) . "%\" bgcolor=\"$c\"><img width=\"1\" height=\"14\" alt=\"\"></td>" : '';
    return barFrame($cell($d, '#000080') . $cell(max(0, $s), '#8080c0') . $cell(1000 - $d - max(0, $s), '#ffffff'), 400) . ' <tt>' . number_format(100 * $done, 2) . '%</tt>';
}

// The health page body.
function healthPage(string $pool): string {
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

<h3>Operations</h3>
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
<p><small>Dark: verified (blocks read and checked). Light: scanned, i.e. found and queued, in the order
   that keeps the disks reading sequentially.</small></p>
<?php endif; endif; ?>

<h3>Devices</h3>
<?= devicesDiagram($pool, $m) ?>
<p><small>The pool, then a branch for each class of vdev it has (data, and any special, dedup, log,
   cache or spare devices), then each vdev with its devices. Hover over a device for its full name.
   Each cylinder is one physical device, its height going by its size. The coloured part is
   its vdev's allocated share: ZFS spreads a vdev's data evenly over its disks, so they fill together.
   Green is online, orange online with errors, yellow degraded, red faulted or missing, grey offline.
   Errors are read/write/checksum since the last <tt>zpool clear</tt>; busy is the share of the last
   full minute the disk had I/O outstanding, marked red when the disk needs over 1.5&times; its vdev
   siblings' busy time per MiB moved: slower at the same work, it holds the others up. SMART data needs root, so it isn't shown here.</small></p>

<h3>Performance</h3>
<p>Range:
<?php foreach (RANGES as $r => $secs): ?>
  <?= $r === $range ? "<b>[$r]</b>" : '[<a href="' . h(url(array_merge($_GET, ['r' => $r]))) . "\">$r</a>]" ?>
<?php endforeach; ?></p>
<?php $leaves = array_merge(...array_map(fn($g) => $g['leaves'], $groups));
    $notes = [
        'Pool' => [POOL_GRAPHS, 'Averages of a 50-second <tt>zpool iostat</tt> sample taken each minute (it keeps no running
           totals, so the last 10 seconds of each minute go unseen). Bandwidth and operations count parity too.
           Disk latency is the time a request spent at the disk,
           not counting the time it queued in ZFS first (scrub and resilver reads queue on purpose).
           Shaded bands, here and below, mark when a scrub, resilver or other pool operation was running.'],
        'Disks' => [DISK_GRAPHS, 'From each disk\'s running totals since boot (<tt>iostat -I</tt>), read every minute, so
           every second is counted. Bandwidth and operations are reads plus writes; average latency is service
           time per request over both, as the totals don\'t split it.'],
    ];
    $shown = 0;
    foreach ($notes as $heading => [$list, $note]):
        $ok = array_filter(array_keys($list), fn($g) => graphArgs($pool, $g, RANGES[$range], $leaves) !== null);
        if (!$ok) continue;
        $shown++; ?>
<h4><?= $heading ?></h4>
<?php foreach ($ok as $g): ?>
<img src="<?= h(url(['png' => 'rrd', 'pool' => $pool, 'g' => $g, 'r' => $range, 't' => intdiv(time(), 60)])) ?>" alt="<?= h(GRAPHS[$g]) ?>" align="top" hspace="2" vspace="2">
<?php endforeach; ?>
<br clear="all">
<p><small><?= $note ?></small></p>
<?php endforeach;
    if (!$shown): ?>
<p><i>No history yet: <tt>collect.php</tt> records it once a minute into <tt><?= RRD_DIR ?></tt>, run from
   cron (<tt>zfs-navigator.cron</tt>). Is it installed?</i></p>
<?php endif;
    return ob_get_clean();
}


// --- Cylinder PNG cache --------------------------------------------------------------------
// Rendered cylinders are kept in CACHE_DIR as <key>.png, the key being a hash of the layout:
// whole-pixel geometry, label text (sizes as displayed, so units included) and scale. The
// same picture is only drawn once, and a request whose key is already cached is answered
// before any zfs command runs. Files unused for CACHE_DAYS are swept when a new one is written.
const CACHE_DIR = '/var/cache/zfs-navigator';
const CACHE_DAYS = 7;

function cylinderKey(array $c): string { return md5(serialize($c)); }

// Delete cached PNGs unused for CACHE_DAYS (the fast path below touches a file it serves).
function sweepCache(): void {
    foreach (glob(CACHE_DIR . '/*.png') ?: [] as $old)
        if (filemtime($old) < time() - CACHE_DAYS * 86400) @unlink($old);
}

function sendPng(string $file, bool $immutable): void {
    header('Content-Type: image/png');
    header('Content-Length: ' . filesize($file));
    // The key is in the URL, so a given URL always means the same picture.
    header('Cache-Control: ' . ($immutable ? 'public, max-age=31536000, immutable' : 'no-cache'));
    readfile($file);
}

if (isset($_GET['png']) && preg_match('/^[0-9a-f]{32}$/', $_GET['v'] ?? '')
        && is_file($f = CACHE_DIR . "/{$_GET['v']}.png")) {
    @touch($f);                                    // keep it from being swept while in use
    sendPng($f, true);
    exit;
}

// ?png=rrd&pool=POOL&g=GRAPH&r=RANGE: an I/O history graph for the health page, drawn by rrdtool.
if (($_GET['png'] ?? '') === 'rrd') {
    $p = $_GET['pool'] ?? '';
    $st = in_array($p, array_column(rows(ZPOOL, ['list', '-H', '-o', 'name']), 0), true) ? poolStatus($p) : null;
    $args = $st && isset(GRAPHS[$_GET['g'] ?? ''], RANGES[$_GET['r'] ?? ''])
        ? graphArgs($p, $_GET['g'], RANGES[$_GET['r']], array_merge(...array_map(fn($g) => $g['leaves'], annotateLeaves(vdevGroups($st)))))
        : null;
    $png = $args ? shell_exec(RRDTOOL . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>/dev/null') : null;
    if (!$png || !str_starts_with($png, "\x89PNG")) { http_response_code(404); exit; }
    header('Content-Type: image/png');
    header('Cache-Control: max-age=60');            // a new sample arrives once a minute
    echo $png;
    exit;
}

// ?png=devices&pool=POOL&t=MINUTE: the health page's devices diagram. It shows each disk's
// busy %, which changes every minute, so it is drawn on each request rather than cached on disk.
if (($_GET['png'] ?? '') === 'devices') {
    $p = $_GET['pool'] ?? '';
    $m = in_array($p, array_column(rows(ZPOOL, ['list', '-H', '-o', 'name']), 0), true) ? poolModel($p) : null;
    if (!$m || !function_exists('imagepng')) { http_response_code(404); exit; }
    header('Content-Type: image/png');
    header('Cache-Control: max-age=60');            // a new sample arrives once a minute
    imagepng(devicesImage(devicesLayout($p, $m)));
    exit;
}

$pools = rows(ZPOOL, ['list', '-Hp', '-o', 'name,size,alloc,free,frag,cap,dedup,health']);
$poolNames = array_column($pools, 0);
$datasets = rows(ZFS, ['list', '-Hp', '-t', 'filesystem,volume', '-o',
    'name,type,used,avail,refer,usedbysnapshots,compressratio,mountpoint,written']);
$dsNames = array_column($datasets, 0);
$GEO = [];
foreach ($datasets as $d) {
    if (!in_array($d[0], $poolNames, true)) continue;
    $GEO[$d[0]] = geometry($d[0], (float)$d[3], poolStatus($d[0]))
        ?? ['raw' => $d[2] + $d[3], 'rawFree' => (float)$d[3], 'old' => 1.0, 'free' => (float)$d[3],
            'zfsFree' => (float)$d[3], 'expanded' => []];
}

$snaps = rows(ZFS, ['list', '-Hp', '-t', 'snapshot', '-o', 'name,used,refer,creation,written,createtxg']);
$HELD = heldBySnapshot($snaps, $datasets);

// ?png=coverage&of=DATASET: what each of its snapshots captured (moves with the clock, so not cached).
if (($_GET['png'] ?? '') === 'coverage') {
    $c = in_array($_GET['of'] ?? '', $dsNames, true) ? coverageLayout($_GET['of'], $snaps, $datasets) : null;
    if (!$c || !function_exists('imagepng')) { http_response_code(404); exit; }
    header('Content-Type: image/png');
    header('Cache-Control: no-cache');
    imagepng(coverageImage($c));
    exit;
}

// ?png=1&of=DATASET&v=KEY: the cylinder image for the page's <img>, not cached yet (or the
// data changed since the page was drawn: then the current picture, not to be kept by the browser).
if (isset($_GET['png'])) {
    $c = in_array($_GET['of'] ?? '', $dsNames, true) ? cylinderLayout($_GET['of'], $datasets) : null;
    if (!$c || !function_exists('imagepng')) { http_response_code(404); exit; }
    $key = cylinderKey($c);
    $file = CACHE_DIR . "/$key.png";
    if (!is_file($file)) {
        $tmp = CACHE_DIR . "/.$key." . getmypid();
        if (is_dir(CACHE_DIR) && is_writable(CACHE_DIR) && imagepng(cylinderImage($c), $tmp) && rename($tmp, $file)) {
            sweepCache();
        } else {
            @unlink($tmp);                         // no usable cache: just draw it
            header('Content-Type: image/png');
            header('Cache-Control: no-cache');
            imagepng(cylinderImage($c));
            exit;
        }
    }
    sendPng($file, ($_GET['v'] ?? '') === $key);
    exit;
}


$snapCount = [];
foreach ($snaps as $s) {
    $ds = strstr($s[0], '@', true);
    $snapCount[$ds] = ($snapCount[$ds] ?? 0) + 1;
}

$pool = $_GET['pool'] ?? null;
$ds = $_GET['ds'] ?? null;
$healthPool = $_GET['health'] ?? null;
if ($healthPool === '') $healthPool = $poolNames[0] ?? '';
$view = $healthPool !== null ? 'health' : (isset($_GET['schedule']) ? 'schedule' : ($pool !== null ? 'pool' : ($ds !== null ? 'ds' : 'home')));
if ($view === 'health' && !in_array($healthPool, $poolNames, true)) $view = 'missing';
$every = $view === 'health' && in_array((int)($_GET['every'] ?? 0), REFRESH, true) ? (int)($_GET['every'] ?? 0) : 0;
if ($view === 'pool' && !in_array($pool, $poolNames, true)) $view = 'missing';
if ($view === 'ds' && !in_array($ds, $dsNames, true)) $view = 'missing';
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
foreach ($poolNames as $pn) $nav["health:$pn"] = ['Health of ' . h($pn), url(['health' => $pn])];
$nav['schedule'] = ['Snapshot schedule', url(['schedule' => ''])];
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

<?php if ($view === 'home'): ?>
<?php foreach ($poolNames as $name): if ($c = cylinder($name, $datasets)): ?>
<h2>Space in <?= h($name) ?></h2>
<?= $c ?>
<?php endif; endforeach; ?>

<h2>Pools</h2>
<?= TABLE ?>>
  <tr bgcolor="#e0e0e0"><th>Pool</th><th>Health</th><th>Raw size</th><th>Raw allocated</th><th>Raw free</th><th>Free for data</th><th>Capacity</th><th>Frag</th><th>Dedup</th></tr>
<?php foreach (array_values($pools) as $i => [$name, $sz, $alloc, $free, $frag, $cap, $dedup, $health]): ?>
  <tr bgcolor="<?= shade($i) ?>">
    <td><b><a href="<?= url(['pool' => $name]) ?>"><?= h($name) ?></a></b></td>
    <td><a href="<?= h(url(['health' => $name])) ?>"><font color="<?= $health === 'ONLINE' ? '#008000' : '#ff0000' ?>"><b><?= h($health) ?></b></font></a></td>
    <td align="right"><tt><?= size($sz) ?></tt></td>
    <td align="right"><tt><?= size($alloc) ?></tt></td>
    <td align="right"><tt><?= size($free) ?></tt></td>
    <td align="right"><tt><?= isset($GEO[$name]) ? size($GEO[$name]['free']) : '-' ?></tt></td>
    <td nowrap><?= bar((float)$alloc, (float)$sz) ?> <tt><?= h($cap) ?>%</tt></td>
    <td align="right"><tt><?= h($frag) ?>%</tt></td>
    <td align="right"><tt><?= h($dedup) ?>x</tt></td>
  </tr>
<?php endforeach; ?>
<?= TABLE_END ?>
<p><small>Raw figures include parity. Free for data is what new writes can use, after parity and ZFS's reserved slop space.</small></p>
<?php foreach ($poolNames as $name) echo expansionNote($name); ?>


<h2>Datasets (<?= count($datasets) ?>)</h2>
<?= TABLE ?> class="sortable">
  <thead><tr bgcolor="#e0e0e0">
    <th data-sort="s">Name</th><th data-sort="n">Used</th><th data-sort="n">Share of pool</th>
    <th data-sort="n">Free</th><th data-sort="n">Refer</th><th data-sort="n">Snap space</th><th data-sort="n">Snaps</th>
    <th data-sort="n">Ratio</th><th data-sort="s">Mountpoint</th>
  </tr></thead>
  <tbody>
<?php foreach (array_values($datasets) as $i => [$name, $type, $used, $avail, $refer, $usnap, $ratio, $mnt]):
    $depth = substr_count($name, '/');
    $raw = rawBytes($name, (float)$used);
    $poolRaw = geo($name)['raw'];
    $pct = $poolRaw > 0 ? 100 * $raw / $poolRaw : 0;
    $realFree = realFree($name, (float)$avail);
    $n = $snapCount[$name] ?? 0; ?>
  <tr bgcolor="<?= shade($i) ?>">
    <?= td(str_repeat('&nbsp;&nbsp;&nbsp;&nbsp;', $depth) . '<a href="' . url(['ds' => $name]) . '">' . h($name) . '</a>'
           . ($type === 'volume' ? ' <i>(volume)</i>' : ''), $name) ?>
    <?= td('<tt>' . size($used) . '</tt>', $used, 'right') ?>
    <?= td(bar($raw, $poolRaw) . '<tt>' . number_format($pct, 1) . '%</tt>', $pct) ?>
    <?= td('<tt>' . size($realFree) . '</tt>', $realFree, 'right') ?>
    <?= td('<tt>' . size($refer) . '</tt>', $refer, 'right') ?>
    <?= td('<tt>' . size($usnap) . '</tt>', $usnap, 'right') ?>
    <?= td($n ? '<a href="' . url(['ds' => $name]) . "#snapshots\">$n</a>" : '0', $n, 'right') ?>
    <?= td('<tt>' . h($ratio) . 'x</tt>', $ratio, 'right') ?>
    <?= td('<tt>' . h($mnt) . '</tt>', $mnt) ?>
  </tr>
<?php endforeach; ?>
  </tbody>
<?= TABLE_END ?>

<?php elseif ($view === 'pool'):
    [, $status] = run(ZPOOL, ['status', '-v', $pool]);
    $props = rows(ZPOOL, ['get', '-H', '-o', 'property,value,source', 'all', $pool]); ?>
<h2>Pool: <?= h($pool) ?></h2>
<?= BOX ?>><tr><td><pre><?= h(implode("\n", $status)) ?></pre></td></tr></table>
<?= propTable($props) ?>

<?php elseif ($view === 'ds'):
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

<?php elseif ($view === 'schedule'):
    $model = scheduleModel($datasets, $snaps);
    $sched = $model['sched'];
    $used = array_column($snaps, 1, 0); ?>
<h2>Snapshot schedule</h2>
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
  <tr bgcolor="#e0e0e0"><th>Interval</th><th>Runs</th><th>Keeps</th><th>Reaches back</th><th>Next run</th><th>Datasets (snapshots now)</th></tr>
<?php foreach (array_values($sched) as $i => $s):
    $on = [];
    foreach ($model['lanes'] as $dsn => $lanes)
        foreach ($lanes as $l)
            if ($l['sched'] === $s && $l['on'])
                $on[] = '<a href="' . h(url(['ds' => $dsn]) . '#snapshots') . '">' . h($dsn) . '</a> (' . count($l['snaps']) . ')'; ?>
  <tr bgcolor="<?= shade($i) ?>">
    <td><b><?= h($s['interval']) ?></b><?= $s['pool'] ? ' <i>(' . h($s['pool']) . ' only)</i>' : '' ?></td>
    <td><?= h(cronText($s['fields'])) ?></td>
    <td align="right"><?= $s['keep'] ?></td>
    <td><?= $s['reach'] ? 'about ' . spanText($s['reach']) : '-' ?></td>
    <td nowrap><tt><?= $s['next'] ? date('D Y-m-d H:i', $s['next']) : '-' ?></tt></td>
    <td><?= $on ? implode('<br>', $on) : '<i>none</i>' ?></td>
  </tr>
<?php endforeach; ?>
<?= TABLE_END ?>

<h3>What each snapshot captured</h3>
<p><small>One chart per dataset, newest at the top. A snapshot holds the changes made between the
   previous snapshot (of any interval) and itself, so each bar runs from the one to the other and the
   black tick is when it was taken; restoring it gets you the dataset as it was at that tick. Beside each
   bar: how long a window that is, and how much data was written in it. Bars are shaded by the schedule
   that took the snapshot: the more often it runs, the lighter. The hollow bar at the top is
   changes since the newest snapshot, not captured yet. An hourly window longer than an hour means the
   snapshots in between took no space and zfstools deleted them.</small></p>
<?php foreach (array_column($datasets, 0) as $dsn): if ($c = coverage($dsn, $snaps, $datasets)): ?>
<h4><a href="<?= h(url(['ds' => $dsn]) . '#snapshots') ?>"><?= h($dsn) ?></a></h4>
<?= $c ?>
<?php endif; endforeach; ?>

<h3>Coming up</h3>
<?php
    $next = [];
    foreach ($sched as $s) if ($s['next']) $next[] = $s;
    usort($next, fn($a, $b) => $a['next'] <=> $b['next']); ?>
<?= TABLE ?>>
  <tr bgcolor="#e0e0e0"><th>When</th><th>Interval</th><th>Dataset</th><th>Likely outcome</th></tr>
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
    <td><a href="<?= h(url(['ds' => $dsn]) . '#snapshots') ?>"><?= h($dsn) ?></a></td>
    <td><?= implode('; ', $what) ?></td>
  </tr>
<?php endforeach; endforeach; endforeach; ?>
<?= TABLE_END ?>
<?php endif; ?>

<?php elseif ($view === 'health'): ?>
<h2>Health of <?= h($healthPool) ?></h2>
<p><small>As of <?= date('H:i:s') ?>. Reload:
<?php foreach (REFRESH as $n): $label = $n ? 'every ' . ($n / 60) . ' min' : 'by hand'; ?>
  <?= $n === $every ? "<b>[$label]</b>" : '[<a href="' . h(url(['health' => $healthPool] + ($n ? ['every' => $n] : []) + (isset($_GET['r']) ? ['r' => $_GET['r']] : []))) . "\">$label</a>]" ?>
<?php endforeach; ?></small></p>
<?= healthPage($healthPool) ?>

<?php else: ?>
<h2>Not found</h2>
<p>No such pool or dataset. <a href="./">Back to the overview</a>.</p>
<?php endif; ?>

<hr>
<address>Generated <?= date('D M j H:i:s Y') ?> by <?= h($host) ?></address>
</td></tr></table>

<?php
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
  <thead><tr bgcolor="#e0e0e0"><th data-sort="s">Property</th><th data-sort="s">Value</th><th data-sort="s">Source</th></tr></thead>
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
  <thead><tr bgcolor="#e0e0e0">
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
?>
<script type="text/javascript">
<!--
// Click a header to sort; type to filter. Old-style JavaScript (ES3, DOM level 1)
// so it runs in old browsers too: no arrows, let/const, forEach, closest or dataset.
function cellText(el) { return typeof el.textContent == 'string' ? el.textContent : el.innerText; }

// Shade the visible rows alternately again, as shade() does in PHP.
function stripe(tb) {
  var j, n = 0;
  for (j = 0; j < tb.rows.length; j++)
    if (tb.rows[j].style.display != 'none')
      tb.rows[j].setAttribute('bgcolor', n++ % 2 ? '#f0f0f0' : '#ffffff');
}

function sortKey(row, i, num) {
  var c = row.cells[i], k = c.getAttribute('data-k');
  if (k === null || k === '') k = cellText(c);
  return num ? (parseFloat(k) || 0) : k.toLowerCase();
}

function sortBy(th) {
  var table = th.parentNode;
  while (table.tagName.toUpperCase() != 'TABLE') table = table.parentNode;
  var tb = table.tBodies[0], i = th.cellIndex, num = th.getAttribute('data-sort') == 'n';
  var dir = th.getAttribute('data-dir') == 'asc' ? -1 : 1;
  var cells = th.parentNode.cells, j, rows = [];
  for (j = 0; j < cells.length; j++) {
    cells[j].removeAttribute('data-dir');
    var last = cells[j].lastChild;
    if (last && last.className == 'arrow') cells[j].removeChild(last);
  }
  th.setAttribute('data-dir', dir > 0 ? 'asc' : 'desc');
  var arrow = document.createElement('span');
  arrow.className = 'arrow';
  arrow.appendChild(document.createTextNode(dir > 0 ? ' ^' : ' v'));
  th.appendChild(arrow);
  for (j = 0; j < tb.rows.length; j++) rows[rows.length] = tb.rows[j];
  rows.sort(function (a, b) {
    var x = sortKey(a, i, num), y = sortKey(b, i, num);
    return (x > y ? 1 : x < y ? -1 : 0) * dir;
  });
  for (j = 0; j < rows.length; j++) tb.appendChild(rows[j]);
  stripe(tb);
}

function filterRows(group, q) {
  var tables = document.getElementsByTagName('table'), t, j;
  q = q.toLowerCase();
  for (t = 0; t < tables.length; t++) {
    var g = tables[t].getAttribute('data-group') || tables[t].id;
    if (g != group || !tables[t].tBodies.length) continue;
    var rows = tables[t].tBodies[0].rows;
    for (j = 0; j < rows.length; j++)
      rows[j].style.display = q && cellText(rows[j]).toLowerCase().indexOf(q) < 0 ? 'none' : '';
    stripe(tables[t].tBodies[0]);
  }
}

(function () {
  var ths = document.getElementsByTagName('th'), ins = document.getElementsByTagName('input'), j;
  for (j = 0; j < ths.length; j++)
    if (ths[j].getAttribute('data-sort')) ths[j].onclick = function () { sortBy(this); };
  for (j = 0; j < ins.length; j++)
    if (ins[j].getAttribute('data-filter'))
      ins[j].onkeyup = function () { filterRows(this.getAttribute('data-filter'), this.value); };
})();
// -->
</script>
</body>
</html>
