<?php
// ZFS Navigator: the snapshot schedule and its coverage charts.
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page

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
    $bg = imagecolorallocate($im, 0xc0, 0xc0, 0xc1);   // see-through, so the page's paper shows
    imagecolortransparent($im, $bg);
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
    $src = h(pageUrl('./', ['png' => 'coverage', 'of' => $ds, 't' => $c['now']]));
    return "<img src=\"$src\" width=\"{$c['w']}\" height=\"{$c['h']}\" border=\"0\" alt=\"What each snapshot of " . h($ds) . " captured\">\n";
}
