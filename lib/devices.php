<?php
// ZFS Navigator: the devices diagram.
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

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
    imagecolortransparent($im, $col('#c0c0c1'));      // see-through, so the page's paper shows
    imagefill($im, 0, 0, $col('#c0c0c1'));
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
            $bw = $f['colW'] - 12 - 28;                                    // the column's width, less margins and room for "100%"
            $bx = $ccx - intdiv($f['colW'], 2) + 6;
            imagefilledrectangle($im, $bx, $y, $bx + $bw - 1, $y + 8, $col(BAR_EMPTY));
            if ($c['busy'] > 0) imagefilledrectangle($im, $bx, $y, $bx + (int)round(($bw - 1) * min(100, $c['busy']) / 100), $y + 8, $col('#000080'));
            imagestring($im, 2, $bx + $bw + 4, $y - 3, $label, $black);
        }
    }
    return $im;
}

// The page side: the <img> (?png=devices, a new URL each minute), its image map and the key.
function devicesDiagram(string $pool, array $m): string {
    global $BASE;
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
    $src = h(pageUrl('./', ['png' => 'devices', 'pool' => $pool, 'u' => $BASE, 't' => intdiv(time(), 60)]));
    return "<img src=\"$src\" width=\"{$L['w']}\" height=\"{$L['h']}\" border=\"0\" usemap=\"#devices\" alt=\"Devices of " . h($pool) . "\">\n"
         . "<map name=\"devices\">\n$areas</map>\n";
}
