<?php
// ZFS Navigator: the space cylinder and its PNG cache.
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

// --- The cylinder ----------------------------------------------------------------------
// $parent's space as a cylinder, stacked bottom up: each direct child dataset/volume
// (largest first), the parent's own data, then free space. Each section's snapshot space
// sits on top of its data, split into dithered groups (by frequency or age). Labels sit to the right, joined to their section by a
// leader line. Heights go by weight() (the cylinder scale setting) of raw bytes, so they add
// up exactly whatever the vdev geometry; labels show ZFS's figures (free: corrected for
// RAIDZ expansion). It is drawn as a PNG by GD (?png=1&of=NAME) so old browsers can show it;
// the page links its sections and labels with an image map.

const CYL_FONT = 5, CYL_FONT2 = 3;  // GD built-in bitmap fonts: 9x15 (bold) and 7x13
const CYL_SUB_CHARS = 44;            // a label's second line wraps after this many characters

// Text broken into lines of at most $max characters, after a comma or semicolon where it can.
function wrapWords(string $s, int $max): array {
    $lines = [''];
    foreach (preg_split('/(?<=[,;]) /', $s) as $w) {
        $n = count($lines) - 1;
        if ($lines[$n] !== '' && strlen($lines[$n]) + 1 + strlen($w) > $max) $lines[] = $w;
        else $lines[$n] .= ($lines[$n] === '' ? '' : ' ') . $w;
    }
    return $lines;
}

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
            'sub' => !$groups ? [] : wrapWords(plainSize($data) . ' data; snapshots: ' . implode(', ', array_map(
                         fn($g) => $g[0] . ' ' . plainSize($g[1]), array_reverse($groups))), CYL_SUB_CHARS),   // e.g. "hourly 40.0 GiB"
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

    // Labels top to bottom, each at its section's height, pushed apart so none overlap: down
    // from the top, then back up from the cylinder's foot (or lower, if there are too many
    // labels to fit above it; the legend then moves down below them).
    // Each label needs 40px to the next, more when its second line wraps onto further lines.
    $labels = array_reverse($labels);
    $minY = 10;
    foreach ($labels as &$l) $l['need'] = max(40, 27 + 13 * count($l['sub']));
    unset($l);
    $prev = null;
    foreach ($labels as &$l) { $l['y'] = $prev ? max($l['at'], $prev['y'] + $prev['need']) : max($l['at'], $minY); $prev = $l; }
    unset($l);
    $last = end($labels);
    $maxY = max($H + 2 * $ry - 14, $minY + array_sum(array_column($labels, 'need')) - $last['need']);
    for ($i = count($labels) - 1, $next = null; $i >= 0; $i--) {
        $labels[$i]['y'] = max($minY, min($labels[$i]['y'], $next === null ? $maxY : $next - $labels[$i]['need']));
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
        $textW = max($textW, $w, ...array_map(fn($s) => strlen($s) * imagefontwidth(CYL_FONT2), $l['sub'] ?: ['']));
    }
    unset($l);

    // Legend for the snapshot patterns, in a row under the cylinder and the last label (clearing
    // its further lines).
    $below = end($labels)['y'] + 19 + 13 * count(end($labels)['sub']);
    $legendY = (int)max($H + 2 * $ry + 18, $below);
    $legendW = $legend ? strlen('Snapshot space:') * imagefontwidth(CYL_FONT2) + 8
                       + array_sum(array_map(fn($l) => 30 + strlen($l) * imagefontwidth(CYL_FONT2) + 14, array_keys($legend))) : 0;

    return ['parent' => $parent, 'rx' => $rx, 'ry' => $ry, 'H' => $H, 'L' => $L, 'R' => $R, 'cx' => $cx, 'tx' => $tx,
            'w' => max($tx + $textW + 10, $L + $legendW),
            'h' => (int)max($H + 2 * $ry + 6, $below, $legend ? $legendY + 20 : 0),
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
    $bg = imagecolorallocate($im, 0xc0, 0xc0, 0xc1);   // transparent: a colour nothing else uses
    imagecolortransparent($im, $bg);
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
        foreach ($l['sub'] as $k => $s) imagestring($im, CYL_FONT2, $c['tx'], $y1 + $fh + 3 + 13 * $k, $s, $grey);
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
        $href = h(pageUrl('dataset.php', ['ds' => $l['link']]));
        $alt = h($l['text']);
        $areas .= '<area shape="rect" coords="' . implode(',', $l['box']) . "\" href=\"$href\" alt=\"$alt\" title=\"$alt\">\n";
        $pts = [];                                  // the section's front face: top arc, then bottom arc back
        for ($i = 0; $i <= 8; $i++) { $x = $c['L'] + $i * ($c['R'] - $c['L']) / 8; $pts[] = (int)$x . ',' . (int)($l['top'] + cylDy($c, $x)); }
        for ($i = 8; $i >= 0; $i--) { $x = $c['L'] + $i * ($c['R'] - $c['L']) / 8; $pts[] = (int)$x . ',' . (int)($l['bottom'] + cylDy($c, $x)); }
        $areas .= '<area shape="poly" coords="' . implode(',', $pts) . "\" href=\"$href\" alt=\"$alt\" title=\"$alt\">\n";
    }
    $src = h(pageUrl('./', ['png' => 1, 'of' => $parent, 'v' => cylinderKey($c)]));
    $note = 'Dithered sections are snapshot space, grouped ' . (setting('bands') === 'age' ? 'by age' : 'by frequency')
          . ': old data counts toward the youngest snapshot that still holds it, since that is the one whose '
          . 'deletion frees it (with snapshots expiring oldest first). '
          . 'Shares are of raw disk space. '
          . (setting('scale') === 'log'
             ? 'Logarithmic scale: section heights go by the log of their size, so small sections show but proportions do not.'
             : 'Linear scale: section heights are proportional to size.');
    return "<img src=\"$src\" width=\"{$c['w']}\" height=\"{$c['h']}\" border=\"0\" usemap=\"#cyl$uid\" alt=\"Space in " . h($parent) . "\">\n"
         . "<map name=\"cyl$uid\">\n$areas</map>\n" . note($note);
}

// --- Cylinder PNG cache --------------------------------------------------------------------
// Rendered cylinders are kept in CACHE_DIR as <key>.png, the key being a hash of the layout:
// whole-pixel geometry, label text (sizes as displayed, so units included) and scale. The
// same picture is only drawn once, and a request whose key is already cached is answered
// before any zfs command runs. Files unused for CACHE_DAYS are swept when a new one is written.
const CACHE_DIR = '/var/cache/zfs-navigator';
const CACHE_DAYS = 7;

function cylinderKey(array $c): string { return md5('paper' . serialize($c)); }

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
