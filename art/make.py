#!/usr/bin/env python3
"""Draws the app's header, button and icon pictures into ../img/ from the artwork in vendor/
(see vendor/README.md). The results are committed, so this only needs running after changing the
artwork, and only on macOS: photos are read by way of sips and lettering is drawn by Swift.

    python3 -I art/make.py
"""
import functools
import math
import os
import random
import re
import struct
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
sys.dont_write_bytecode = True
sys.path.insert(0, HERE)  # -I leaves the script's own folder off the path
import pic as base  # noqa: E402  (the PNG writer)

base.IMG = os.path.join(HERE, '..', 'img')

# ---------------------------------------------------------------- third-party artwork (see vendor/)
VENDOR = os.path.join(HERE, 'vendor')
KDE = {  # our name -> (KDE 1 file, canvas size)
    'fs16': ('mini-folder', 16), 'volume16': ('mini-kcmpartitions', 16), 
    'ok16': ('mini.checkmark', 16),
    'root16': ('mini-folder_open', 16),
    'disk': ('harddrive_unmount', 32), 'folder': ('folder', 32),
    'status': ('kpm', 32), 'operations': ('exec', 32), 'graphs': ('xload', 32),
    'schedule': ('xclock', 32), 'upcoming': ('plan', 32),
}
NAMED = {'black': '#000000', 'white': '#ffffff'}


RECOLOUR = {'ok16': {'#000000': '#008000'}}     # the black tick, in the green of ONLINE


def xpm(source, name, canvas):
    """A vendor XPM as a picture, centred on a square transparent canvas."""
    with open(os.path.join(VENDOR, 'kde1', source + '.xpm'), encoding='latin-1') as f:
        rows = re.findall(r'^\s*"(.*)"', f.read(), re.M)
    w, h, colours, cpp = (int(v) for v in rows[0].split()[:4])
    pal = {}
    for line in rows[1:colours + 1]:
        value = re.search(r'\bc\s+(\S+)', line[cpp:]).group(1)
        if value.lower() == 'none':
            continue
        grey = re.fullmatch(r'gr[ae]y(\d+)', value, re.I)
        if grey:
            value = '#' + '%02x' % round(int(grey.group(1)) * 2.55) * 3
        elif re.fullmatch(r'#[0-9a-fA-F]{12}', value):
            value = '#' + value[1:3] + value[5:7] + value[9:11]
        value = NAMED.get(value.lower(), value)
        pal[line[:cpp]] = RECOLOUR.get(name, {}).get(value, value)
    p = base.Pic(canvas, canvas)
    for y, line in enumerate(rows[colours + 1:colours + 1 + h]):
        for x in range(w):
            key = line[x * cpp:(x + 1) * cpp]
            if key in pal:
                p.dot((canvas - w) // 2 + x, (canvas - h) // 2 + y, pal[key])
    return p


def trimmed(p):
    """A picture cut down to its painted pixels."""
    xs = [x for row in p.px for x, c in enumerate(row) if c[3]]
    ys = [y for y, row in enumerate(p.px) if any(c[3] for c in row)]
    out = base.Pic(max(xs) - min(xs) + 1, max(ys) - min(ys) + 1)
    out.px = [row[min(xs):max(xs) + 1] for row in p.px[min(ys):max(ys) + 1]]
    return out


def paste(onto, p, left, top):
    for y, row in enumerate(p.px):
        for x, c in enumerate(row):
            if c[3] and 0 <= left + x < onto.w and 0 <= top + y < onto.h:
                onto.px[top + y][left + x] = c


def flattened(platter, w, h, rim):
    """The platter seen at a slant: its colours squashed into a w by h ellipse, with a rim
    rim pixels thick below it and a fresh one-pixel outline."""
    black, edge = (0, 0, 0, 255), (255, 128, 0, 255)

    def radius(x, y):
        return ((x + .5 - w / 2) / (w / 2)) ** 2 + ((y + .5 - h / 2) / (h / 2)) ** 2

    def face(x, y):
        return 0 <= x < w and 0 <= y < h and radius(x, y) <= 1

    def body(x, y):
        return any(face(x, y - d) for d in range(rim + 1))

    p = base.Pic(w, h + rim)
    for y in range(h + rim):
        for x in range(w):
            if not body(x, y):
                continue
            around = ((x + 1, y), (x - 1, y), (x, y + 1), (x, y - 1))
            if not all(body(i, j) for i, j in around):
                p.px[y][x] = black
            elif not face(x, y):
                p.px[y][x] = edge
            else:
                c = platter.px[int((y + .5) * platter.h / h)][int((x + .5) * platter.w / w)]
                if not c[3] or (c == black and radius(x, y) > .25):   # keep the hub, not the old outline
                    c = edge
                p.px[y][x] = black if not face(x, y + 1) else c
    return p


def composites():
    # Pools: three flattened platters in a stack, bottom one first.
    disc = flattened(trimmed(xpm('mini-kcmdevices', '', 16)), 28, 11, 2)
    p = base.Pic(32, 32)
    for top in (18, 10, 2):
        paste(p, disc, 2, top)
    p.save('pools')
    # Sidebar icons: centred by their painted pixels, with a thin white glow so that their
    # dark lines show on the periwinkle.
    for name, source in (('ruler16', 'ruler'), ('bars16', 'mini-xload'), ('camera16', 'mini-camera')):
        art = trimmed(xpm(source, '', 16))
        flat = base.Pic(20, 20)
        paste(flat, art, (20 - art.w) // 2, (20 - art.h) // 2)
        p = base.Pic(20, 20)
        for y in range(20):
            for x in range(20):
                if flat.px[y][x][3]:
                    p.px[y][x] = flat.px[y][x]
                elif any(flat.px[j][i][3] for j in range(max(0, y - 1), min(20, y + 2))
                         for i in range(max(0, x - 1), min(20, x + 2))):
                    p.px[y][x] = (255, 255, 255, 190)
        p.save(name)
    # Snapshots: the small camera at twice its size.
    small = xpm('mini-camera', '', 16)
    p = base.Pic(32, 32)
    for y in range(32):
        for x in range(32):
            p.px[y][x] = small.px[y // 2][x // 2]
    p.save('snapshots')


# ---------------------------------------------------------------- retouching the photos
def smooth_platter(px):
    """Takes the scratch rings off the platter: its bare surface is replaced by a smooth
    surface fitted to its own lighting. The hub and the head arm are left alone."""
    h, w = len(px), len(px[0])
    turn = math.radians(8)
    arm = ((0, 0), (150, 0), (150, 90), (200, 180), (200, 316), (150, 316), (45, 120), (0, 40))

    def on_arm(x, y):
        inside = False
        for (x0, y0), (x1, y1) in zip(arm, arm[1:] + arm[:1]):
            if (y0 > y) != (y1 > y) and x < x0 + (x1 - x0) * (y - y0) / (y1 - y0):
                inside = not inside
        return inside

    def outside(x, y):                              # of the hub: 1 on its rim, more beyond
        dx, dy = x - 550, y - 290
        u = dx * math.cos(turn) + dy * math.sin(turn)
        v = dy * math.cos(turn) - dx * math.sin(turn)
        return math.hypot(u / 314, v / 208)

    def terms(x, y):
        u, v = x / w - .5, y / h - .5
        return [u ** i * v ** j for i in range(5) for j in range(5 - i)]

    n = len(terms(0, 0))
    a = [[0.0] * (n + 3) for _ in range(n)]         # normal equations, one right side per channel
    for y in range(0, h, 4):
        for x in range(0, w, 4):
            if outside(x, y) < 1.03 or on_arm(x, y):
                continue
            t = terms(x, y)
            for i in range(n):
                for j, value in enumerate(t + list(px[y][x])):
                    a[i][j] += t[i] * value
    for i in range(n):                              # Gauss-Jordan
        pivot = max(range(i, n), key=lambda r: abs(a[r][i]))
        a[i], a[pivot] = a[pivot], a[i]
        a[i] = [v / a[i][i] for v in a[i]]
        for r in range(n):
            if r != i:
                f = a[r][i]
                a[r] = [v - f * q for v, q in zip(a[r], a[i])]
    for y in range(h):
        for x in range(w):
            far = outside(x, y)
            if far <= 1 or on_arm(x, y):
                continue
            t, mix_in = terms(x, y), min(1, (far - 1) / .04)
            px[y][x] = tuple(min(255, max(0, round(
                old + (sum(a[i][n + c] * t[i] for i in range(n)) - old) * mix_in))) for c, old in enumerate(px[y][x]))


def erase_logo(px):
    """Paints the railway's logo out of the clock face, blending each row across from one side
    of it to the other."""
    left, top, right, bottom = 479, 461, 541, 484
    for y in range(top, bottom + 1):
        a, b = px[y][left], px[y][right]
        for x in range(left + 1, right):
            k = (x - left) / (right - left)
            px[y][x] = tuple(round(p + (q - p) * k) for p, q in zip(a, b))


RETOUCH = {'platter.jpg': smooth_platter, 'clock.jpg': erase_logo}


def photo(path):
    """The pixels of a photo, top row first, by way of macOS's sips and a BMP."""
    with tempfile.TemporaryDirectory() as tmp:
        bmp = os.path.join(tmp, 'p.bmp')
        subprocess.run(['sips', '-s', 'format', 'bmp', path, '--out', bmp], check=True, capture_output=True)
        with open(bmp, 'rb') as f:
            data = f.read()
    start, w, h, bits = struct.unpack_from('<I4xii2xH', data, 10)[0:4]
    step, stride = bits // 8, (w * bits // 8 + 3) & ~3
    rows = [[tuple(data[start + y * stride + x * step + c] for c in (2, 1, 0)) for x in range(w)] for y in range(abs(h))]
    return rows[::-1] if h > 0 else rows


# ---------------------------------------------------------------- pictures made from photos
BAYER = ((0, 8, 2, 10), (12, 4, 14, 6), (3, 11, 1, 9), (15, 7, 13, 5))


def mix(x, y, t, a, b):
    """Ordered dither from colour a to colour b as t goes 0 to 1."""
    return b if t * 16 > BAYER[y % 4][x % 4] + .5 else a


def greys(name, box, w, h):
    """The part box (left, top, right, bottom) of a vendor photo, shrunk to w by h and
    returned as brightness 0 to 1, stretched so that it uses the whole range. The box may run
    past the right or bottom edge, which repeats the edge pixels (they are faded out there)."""
    px = photo(os.path.join(VENDOR, 'photos', name))
    if name in RETOUCH:
        RETOUCH[name](px)
    left, top, right, bottom = box
    out = []
    for j in range(h):
        row = []
        for i in range(w):
            ys = range(int(top + j * (bottom - top) / h), int(top + (j + 1) * (bottom - top) / h))
            xs = range(int(left + i * (right - left) / w), int(left + (i + 1) * (right - left) / w))
            block = [px[min(y, len(px) - 1)][min(x, len(px[0]) - 1)] for y in ys for x in xs]
            row.append(sum(.299 * r + .587 * g + .114 * b for r, g, b in block) / len(block) / 255)
        out.append(row)
    ordered = sorted(v for row in out for v in row)
    low, high = ordered[len(ordered) // 100], ordered[-len(ordered) // 50]
    return [[min(1, max(0, (v - low) / (high - low))) for v in row] for row in out]


def tinted(photo_name, box, tint, w, h, photo_w, gamma=1.0):
    """A w by h picture in the CompuServe 3.0 manner, as rows of colours: the photo on the left
    in shades of one colour (black, through the tint, to white), fading into the plain tint on
    the right, where the name goes."""
    t = base.rgb(tint)
    ramp = [tuple(c // 6 for c in t), tuple(c * 3 // 5 for c in t), t,
            tuple((c + 255) // 2 for c in t), tuple((c + 255 * 7) // 8 for c in t)]
    shot = greys(photo_name, box, photo_w, h)
    fade_from = photo_w * .45
    out = []
    for y in range(h):
        line = []
        for x in range(w):
            if x >= photo_w:
                line.append(t)
                continue
            plain = min(1, max(0, (x - fade_from) / (photo_w - fade_from))) ** 1.3
            at = (shot[y][x] ** gamma * (1 - plain) + .5 * plain) * (len(ramp) - 1)
            i = min(int(at), len(ramp) - 2)
            line.append(mix(x, y, at - i, ramp[i], ramp[i + 1]))
        out.append(line)
    return out


@functools.lru_cache(maxsize=None)
def lettering(text, colour, w, h, scale=1, margin=7, plain=False):
    """The name as w by h RGBA pixels (premultiplied), from label.swift."""
    data = subprocess.run(['swift', os.path.join(HERE, 'label.swift'), str(w), str(h), colour, text, str(scale),
                           str(margin)] + ["plain"] * plain,
                          check=True, capture_output=True).stdout
    return [[data[(y * w + x) * 4:(y * w + x) * 4 + 4] for x in range(w)] for y in range(h)]


# ---------------------------------------------------------------- the sidebar's index tabs
# The tabs are drawn as windows onto one scene, measured in CSS pixels: the column of tabs
# stacked with no gaps, x running 0 to BUTTON_W, and the page's edge down its right-hand side.
# Every edge comes from a true distance to an outline (segments and arcs), so a corner is
# round at any scale, its edge is antialiased by how far a pixel's centre is from it, and two
# pictures that meet (the open tab and its neighbours) agree where they meet.
RADIUS = 7        # the outer corners' radius and the curves into the strip, CSS pixels
SWELL = 4         # how far in the cushion's edges rise; kept well under RADIUS
LIGHT = .9        # how strongly the cushion's edges are lit and shaded
EDGE = (32, 16, 16)              # the page's edge, and the open tab's outline: dark, faintly warm
SHADOW, SHADOW_W = .4, 9         # the shadow the page casts on the tabs under it: depth, width


def smooth(t):
    t = min(1.0, max(0.0, t))
    return t * t * (3 - 2 * t)


def seg_dist(px, py, ax, ay, bx, by):
    dx, dy = bx - ax, by - ay
    t = min(1.0, max(0.0, ((px - ax) * dx + (py - ay) * dy) / (dx * dx + dy * dy)))
    return math.hypot(px - ax - t * dx, py - ay - t * dy)


def arc_dist(px, py, cx, cy, r, a0, a1):
    """Distance to the arc of centre (cx, cy), radius r, from angle a0 to a1 (radians, y down)."""
    a = (math.atan2(py - cy, px - cx) - a0) % (2 * math.pi)
    if a <= a1 - a0:
        return abs(math.hypot(px - cx, py - cy) - r)
    return min(math.hypot(px - cx - r * math.cos(b), py - cy - r * math.sin(b)) for b in (a0, a1))


def tab_d(x, y, top, h):
    """How far (x, y) is inside a tab running from top for h, with rounded left corners and no
    right end (it runs on under the page); negative outside."""
    r = RADIUS
    if x < r and (y < top + r or y > top + h - r):
        return r - math.hypot(x - r, y - (top + r if y < top + r else top + h - r))
    return min(x, y - top, top + h - y)


class Page:
    """The page: everything from the sidebar's last column rightwards, and with a tab open,
    that tab too, joined to the page's edge above and below it by curves of RADIUS. Its edge is at the right of a sidebar width wide. d() is how far a point is inside its outline."""

    def __init__(self, top=None, width=None):
        self.top = top
        self.edge = (width or BUTTON_W) - 1
        if top is None:
            return
        r, e, b = RADIUS, self.edge, top + BUTTON_H
        q = math.pi / 2
        self.arcs = [(r, top + r, r, 2 * q, 3 * q), (r, b - r, r, q, 2 * q),    # outer corners
                     (e - r, top - r, r, 0, q), (e - r, b + r, r, -q, 0)]       # the curves
        self.segs = [(0, top + r, 0, b - r), (r, top, e - r, top), (r, b, e - r, b),
                     (e, top - r, e, top - 1000), (e, b + r, e, b + 1000)]

    def inside(self, x, y):
        e, r, top, b = self.edge, RADIUS, self.top, self.top + BUTTON_H
        if x >= e or tab_d(x, y, top, BUTTON_H) >= 0:
            return True
        if e - r <= x < e:          # in a curve's corner, outside its circle
            if top - r <= y < top:
                return math.hypot(x - (e - r), y - (top - r)) >= r
            if b < y <= b + r:
                return math.hypot(x - (e - r), y - (b + r)) >= r
        return False

    def d(self, x, y):
        if self.top is None:
            return x - self.edge
        far = min(min(arc_dist(x, y, *a) for a in self.arcs), min(seg_dist(x, y, *s) for s in self.segs))
        return far if self.inside(x, y) else -far

    def light(self, x, y):
        """The open tab's dimple: its edges shaded where they face the light, lit where they
        don't, flattening out towards the strip so that it meets it plain."""
        return -cushion(self.d, x, y) * smooth((self.edge - x) / (2 * RADIUS))


def cushion(d, x, y):
    """How lit (x, y) is, -1 to 1, on a cushion whose outline d measures: its edges rise over
    SWELL, lit from the top left. From the distance's own gradient, so it turns smoothly
    round the corners."""
    depth = d(x, y) - 1                          # inside the hairline
    if depth >= SWELL:
        return 0.0
    e = .2
    gx, gy = d(x + e, y) - d(x - e, y), d(x, y + e) - d(x, y - e)
    n = math.hypot(gx, gy) or 1
    t = max(0.0, depth) / SWELL
    return LIGHT * (1 - t) ** 2 * (gx + gy) / n / math.sqrt(2)


def lit(c, light):
    return tuple(min(255.0, max(0.0, v + (255 - v) * light if light > 0 else v * (1 + light))) for v in c)


def over(top, a, under):
    return tuple(u + (t - u) * a for t, u in zip(top, under))


def tab(picture, text, tint, s=1, open_=False, page=None, open_tint=None, top=0, pressed=False, margin=7, ink=None):
    """A navigation tab in its own colour, like an address book's index tabs, with the
    CompuServe 3.0 cushion: the picture fills it, rounded at the outer corners inside a dark
    hairline, its edges swelling up softly (lit from the top left, shaded at the bottom right),
    the name lettered on it. Outside the corners it is transparent.

    Open (the current page), it is part of the page: pressed in, its right side open and
    flattening into the strip of its colour down the page, its top and bottom edges curving
    out into the strip, the name a pixel lower and yellow. Every other tab is under the page:
    its right end runs beneath the page's edge, a dark line with a shadow falling on the tab,
    and where the open tab's curve passes its corner, that cuts across it.

    page is the Page in the tab's own coordinates (the tab runs from top for the picture's
    height); s is the scale: s times the pixels for the same tab. ink letters the name plainly in
    that colour, margin from the right. Returns the picture."""
    h, w = len(picture), len(picture[0])
    tab_h = h / s
    page = page or Page()
    line = tuple(c // 5 for c in base.rgb(tint))
    flat = base.rgb(open_tint or tint)
    pressed = pressed or open_
    move = s if pressed else 0
    pad = 4 * s
    words = lettering(text, ink or ('ffff00' if pressed else 'ffffff'), w - 2 * pad, h - 2 * pad, s, margin,
                      ink is not None) if text else None
    p = base.Pic(w, h)

    def cover(d):
        return min(1.0, max(0.0, d * s + .5))

    for j in range(h):
        y = top + (j + .5) / s
        for i in range(w):
            x = (i + .5) / s
            face = picture[j][i]
            wx, wy = i - pad - move, j - pad - move
            if words and 0 <= wx < w - 2 * pad and 0 <= wy < h - 2 * pad:
                r, g, b, a = words[wy][wx]
                face = tuple(t + u * (255 - a) / 255 for t, u in zip((r, g, b), face))
            dp = page.d(x, y)
            if open_:
                a = cover(dp)
                if not a:
                    continue
                c = over(lit(face, page.light(x, y)), cover(dp - 1), EDGE)
            else:
                d = tab_d(x, y, top, tab_h)
                a = cover(d)
                light = cushion(lambda u, v: tab_d(u, v, top, tab_h), x, y)
                c = over(lit(face, -light * .9 if pressed else light), cover(d - 1), line)
                if dp < 0:                       # the shadow the page casts
                    c = tuple(v * (1 - SHADOW * (1 - smooth(-dp / SHADOW_W))) for v in c)
                ap = cover(dp)                   # the page's edge, and past it the open tab
                if ap:
                    under = over(lit(flat, page.light(x, y)), cover(dp - 1), EDGE)
                    c, a = over(under, ap, c), a + (1 - a) * ap
                if not a:
                    continue
            p.px[j][i] = tuple(int(round(v)) for v in c) + (int(round(255 * a)),)
    return p


SETTINGS_H, SETTINGS_EDGE = 60, 14


def settings_tab(tint, s=1):
    """The settings' tab, always pressed in, under the page like the other tabs, as three
    slices: the top and bottom (SETTINGS_EDGE high) and a middle row repeated down behind the
    settings."""
    w, h = BUTTON_W, SETTINGS_H
    whole = tab([[base.rgb(tint)] * (w * s) for _ in range(h * s)], '', tint, s, pressed=True)

    def rows(a, b):
        p = base.Pic(w * s, b - a)
        p.px = [list(r) for r in whole.px[a:b]]
        return p
    edge = SETTINGS_EDGE
    return rows(0, edge * s), rows(30 * s, 34 * s), rows((h - edge) * s, h * s)


def shadow(d):
    """How dark the page's shadow is at a point d outside its outline."""
    return SHADOW * (1 - smooth(d / SHADOW_W)) if d > 0 else SHADOW


def edge_tile(s=1):
    """The page's edge down the bare grey around the tabs: its dark line, with its shadow on the
    grey, transparent elsewhere (a tile repeated down the sidebar)."""
    p = base.Pic(BUTTON_W * s, 4 * s)
    for i in range(BUTTON_W * s):
        d = BUTTON_W - 1 - (i + .5) / s              # how far short of the page's edge
        for row in p.px:
            row[i] = (0, 0, 0, int(round(255 * shadow(d)))) if d > 0 else EDGE + (255,)
    return p


ROOM = 16         # bare grey above the first tab and below the last: RADIUS + SHADOW_W, for the curve
                  # and all of its shadow


def curve(tint, s=1, above=False):
    """What shows on the grey just below the last tab when it is open, or above the first: its
    curve out into the strip, and its shadow. It lies over edge_tile(), so it adds only the shadow missing there."""
    p = base.Pic(BUTTON_W * s, ROOM * s)
    page = Page(ROOM if above else -BUTTON_H)
    flat = base.rgb(tint)
    for j in range(ROOM * s):
        for i in range(BUTTON_W * s):
            x, y = (i + .5) / s, (j + .5) / s
            d = page.d(x, y)
            a = min(1.0, max(0.0, d * s + .5))
            have = shadow(BUTTON_W - 1 - x)
            dark = max(0.0, 1 - (1 - shadow(-d)) / (1 - have))
            dark *= smooth(x / (2 * RADIUS))     # none at the outer end, where the picture stops
            alpha = a + (1 - a) * dark
            if alpha:
                c = over(lit(flat, page.light(x, y)), min(1.0, max(0.0, (d - 1) * s + .5)), EDGE)
                p.px[j][i] = tuple(int(round(v * a / alpha)) for v in c) + (int(round(255 * alpha)),)
    return p


def band(name, tint, w=32):
    """The strip down the page's edge beside the open tab: its colour, fading out to the right
    (a tile w wide, repeated down the page)."""
    p = base.Pic(w, 4)
    for x in range(w):
        t = x / w
        a = int(round(255 * (1 - t * t * (3 - 2 * t))))   # easing in, so no line where it starts
        for y in range(4):
            p.px[y][x] = base.rgb(tint) + (a,)
    p.save(name)


# ---------------------------------------------------------------- the page background
def paper():
    """A tile of grey mottled paper, which joins itself on every side."""
    size = 128
    chance = random.Random(3)

    def noise(step):
        """Smooth random values -1 to 1 on a grid step pixels apart, wrapping at the edges."""
        n = size // step
        grid = [[chance.uniform(-1, 1) for _ in range(n)] for _ in range(n)]

        def at(x, y):
            i, j, u, v = x // step, y // step, (x % step) / step, (y % step) / step
            top = grid[j][i] * (1 - u) + grid[j][(i + 1) % n] * u
            low = grid[(j + 1) % n][i] * (1 - u) + grid[(j + 1) % n][(i + 1) % n] * u
            return top * (1 - v) + low * v
        return at

    broad, fine = noise(16), noise(4)
    p = base.Pic(size, size)
    for y in range(size):
        for x in range(size):
            v = 207 + 4 * broad(x, y) + 5 * fine(x, y) + chance.uniform(-5, 5)   # quiet behind text
            v = int(min(218, max(196, v)) // 4 * 4)
            p.dot(x, y, '#%02x%02x%02x' % (v, v, v))
    p.save('paper')


# ---------------------------------------------------------------- the header picture
BANNER_H = 88
# Dark to mid blue: navy under the title, brightest where the digits are thickest, settling into
# a darker blue, which holds to the right edge, however wide.
STOPS = ((0, '#001840'), (260, '#001840'), (430, '#082860'), (700, '#144488'), (1100, '#2460a8'),
         (2400, '#103c78'), (5120, '#103c78'))
# The waves the binary digits ride on: period at the drawer and how much it grows per pixel to the
# right (each wave its own, so they weave in and out of step), phase (turns), height, where it
# starts to drift out of the banner (pixels from the drawer; None: it stays) and which way (-1 up,
# 1 down), and its colour. The phases were picked to leave few digits out where waves cross.
WAVES = ((210, 0.08, 0.79, 1.00, None, 0, '#ffffff'),
         (270, 0.26, 0.73, 0.88, None, 0, '#90ccff'),
         (170, 0.29, 0.48, 0.95, None, 0, '#d0e4ff'),
         (280, 0.17, 0.53, 0.90, 700, -1, '#78b8f0'),
         (200, 0.27, 0.09, 0.92, 380, 1, '#b8d8f8'),
         (200, 0.13, 0.95, 0.95, 140, -1, '#88b8e8'))
STREAM = 500                        # where the digits all leave the drawer, from one point
ALNUM = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz'


DRAWER = ('cabinet.jpg', (0, 180, 960, 440), 270, 325, .55)     # photo, crop, left, width, gamma


def digit(p, left, top, ch, colour, height):
    """One binary digit from the 5x7 font, scaled to height pixels and smoothed: each pixel
    takes the colour in proportion to how much of it the scaled glyph covers (4x4 samples)."""
    rows, k = base.FONT[ch].split(), height / 7
    colour = base.rgb(colour)
    for y in range(int(top), int(top + height) + 1):
        for x in range(int(left), int(left + 5 * k) + 1):
            if not (0 <= x < p.w and 0 <= y < p.h):
                continue
            hits = 0
            for sy in range(4):
                for sx in range(4):
                    col = math.floor((x + (sx + .5) / 4 - left) / k)
                    row = math.floor((y + (sy + .5) / 4 - top) / k)
                    hits += 0 <= row < 7 and 0 <= col < 5 and rows[row][col] == '1'
            if hits:
                under = p.px[y][x]
                p.px[y][x] = tuple(round(u + (c - u) * hits / 16) for u, c in zip(under[:3], colour)) + (255,)


def wave(x, period, growth, phase, height, leaves, way):
    """The middle of a digit at x on one of WAVES: a sine whose period is period + growth * s,
    s pixels from the drawer (so its phase is the integral of 1 / that, a logarithm). All start
    from one point at the files, then fan out to the banner's full height; those that
    leave it do so on a sine whose middle slides ever faster up or down."""
    s = x - STREAM
    turns = phase + math.log(1 + growth * s / period) / growth
    opened = 1 - math.exp(-s / 120)
    slide = 0 if leaves is None else way * max(0, s - leaves) ** 2 / 2500
    return 20 + 24 * opened + 36 * opened * height * math.sin(2 * math.pi * turns) + slide


def perlin(chance):
    """One-dimensional Perlin noise, about -1 to 1: drifts smoothly between whole numbers."""
    slopes = [chance.uniform(-1, 1) for _ in range(256)]

    def at(x):
        i, t = int(x), x % 1
        near, far = slopes[i % 256] * t, slopes[(i + 1) % 256] * (t - 1)
        return 2 * (near + (far - near) * t * t * t * (t * (t * 6 - 15) + 10))
    return at


def spells(digits):
    """Whether a string of binary digits has three letters or numerals in a row, read as 7- or
    8-bit ASCII from any starting point."""
    for size in (7, 8):
        for i in range(len(digits) - 3 * size + 1):
            if all(chr(int(digits[i + k * size:i + (k + 1) * size], 2)) in ALNUM for k in range(3)):
                return True
    return False


def meaningless(chance, count):
    """count random binary digits that spell nothing: where they would, the last few are redrawn."""
    out = ''
    while len(out) < count:
        out += chance.choice('01')
        if spells(out[-24:]):
            out = out[:-chance.randint(4, 24)]
    return out


def stream(chance, taken, w, h, *path):
    """Where one wave's digits go, and how many are left out because they would touch those
    already in taken (so the earlier wave passes in front). The digits get steadily further apart
    to the right while Perlin noise bunches them up and stretches them out, gradually. A wave
    that has gone off the top or bottom ends there, and does not come back."""
    drift, spots, missed = perlin(chance), [], 0
    x, n = STREAM, 0
    while x < w:
        y = wave(x, *path)
        if not -5 < y < h + 5:
            break
        if all(abs(x - i) > 4.6 or abs(y - j) > 6.8 for i, j in taken):
            spots.append((x, y))
        else:
            missed += 1
        # the step is measured along the wave, so steep stretches are no thinner than flat ones
        slope = wave(x + 1, *path) - y
        x += max(6.2, (7.8 + (x - STREAM) / 140) * (1 + .55 * drift(n / 7))) / math.hypot(1, slope)
        n += 1
    return spots, missed


def bits(p, s=1):
    """Binary digits streaming out of the drawer's files along WAVES: many streams, crowded where
    they leave it, then fewer, ever further apart and a little fainter. They are laid out in CSS
    pixels and drawn s times that size. Returns each wave's digits as drawn."""
    taken, drawn = [], []
    for k, (*path, colour) in enumerate(WAVES):
        chance = random.Random(11 + k)
        spots, _ = stream(chance, taken, p.w // s, p.h // s, *path)
        taken += spots
        drawn.append(meaningless(chance, len(spots)))
        for (x, y), ch in zip(spots, drawn[-1]):
            size = 6 + 2 * min(1, (x - STREAM) / 300)
            under = p.px[min(p.h - 1, max(0, int(y) * s))][int(x) * s][:3]
            shade = blend(min(.5, (x - STREAM) / 5000), colour, '#%02x%02x%02x' % tuple(under))
            digit(p, (x - size * 5 / 14) * s, (y - size / 2) * s, ch, shade, size * s)
    return drawn


def blend(t, a, b):
    """Colour a to colour b, smoothly, as t goes 0 to 1."""
    return '#%02x%02x%02x' % tuple(round(p + (q - p) * t) for p, q in zip(base.rgb(a), base.rgb(b)))


def banner(s=1):
    """A 5120x88 header, s times that size: navy for the title, then a smooth blue gradient with an
    open filing drawer worked into it and binary digits streaming out of the files on
    intertwined waves."""
    w, h = 5120 * s, BANNER_H * s
    p = base.Pic(w, h, STOPS[0][1])
    stops = [(x * s, c) for x, c in STOPS]
    for (x0, c0), (x1, c1) in zip(stops, stops[1:]):
        for x in range(x0, x1):
            colour = base.rgb(blend((x - x0) / (x1 - x0), c0, c1)) + (255,)
            for row in p.px:
                row[x] = colour

    photo_name, box, left, width, gamma = DRAWER
    left, width = left * s, width * s
    drawer = greys(photo_name, box, width, h)
    for x in range(left, left + width):
        (x0, c0), (x1, c1) = next(pair for pair in zip(stops, stops[1:]) if pair[0][0] <= x < pair[1][0])
        under = [a + (b - a) * (x - x0) / (x1 - x0) for a, b in zip(base.rgb(c0), base.rgb(c1))]
        fade = min(1, (x - left) / (60 * s), (left + width - x) / (60 * s))
        for y in range(h):
            v = drawer[y][x - left] ** gamma
            colour = []
            for c in under:
                lit = c * (.3 + 1.4 * v) if v < .5 else c + (255 - c) * (v - .5) * 1.7
                colour.append(min(255, max(0, round(c + (lit - c) * fade))))
            p.dot(x, y, '#%02x%02x%02x' % tuple(colour))
    bits(p, s)
    return p


BUTTONS = (  # image, name ("|" breaks the line), photo, crop box (5:3), tint, gamma
    ('platter', 'Pools &|Datasets', 'platter.jpg', (0, 110, 500, 410), '#10a0a0', 1.0),
    ('dashboard', 'Performance|& Health', 'dashboard.jpg', (361, 167, 921, 503), '#d04028', .8),
    ('clock', 'Snapshot|schedule', 'clock.jpg', (0, 20, 1133, 700), '#8848c0', .75),
)
BUTTON_W, BUTTON_H, PHOTO_W = 204, 76, 120
SETTINGS_TINT = '#d4d0c8'    # the settings' tab: the warm grey of the table headers
INK = '600020'               # burgundy lettering on it, as the settings' headings are
HIDE_H, SHOW_W = 30, 24      # the Hide tab below it (pressed in: the sidebar is open), and the
                             # width that shrinks to (raised) when the sidebar is hidden


def tabs():
    """Every tab picture: each tab open (-on), under the page (plain), and just above or
    below each open tab (-above-OPEN, -below-OPEN), at 1x and 2x; the settings' tab's slices,
    the strips, and the page's edge on the grey around the tabs."""
    tints = [(name, tint) for name, _, _, _, tint, _ in BUTTONS]
    for name, text, source, box, tint, gamma in BUTTONS:
        for s, suffix in ((1, ''), (2, '-2x')):        # and twice the size, for sharp screens
            picture = tinted(source, box, tint, BUTTON_W * s, BUTTON_H * s, PHOTO_W * s, gamma)
            tab(picture, text, tint, s, open_=True, page=Page(0)).save(name + '-on' + suffix)
            tab(picture, text, tint, s).save(name + suffix)
            for other, colour in tints:             # next to the open tab, whichever it is
                tab(picture, text, tint, s, page=Page(BUTTON_H), open_tint=colour).save(
                    '%s-above-%s%s' % (name, other, suffix))
                tab(picture, text, tint, s, page=Page(-BUTTON_H), open_tint=colour, top=0).save(
                    '%s-below-%s%s' % (name, other, suffix))
        band(name + '-band', tint)
    for s, suffix in ((1, ''), (2, '-2x')):
        for piece, part in zip(settings_tab(SETTINGS_TINT, s), ('top', 'side', 'bottom')):
            piece.save('settings-' + part + suffix)
        for name, text, w, margin in (('hide', '\u00ab Hide', BUTTON_W, 7), ('show', '\u00bb', SHOW_W, 4)):
            tab([[base.rgb(SETTINGS_TINT)] * (w * s) for _ in range(HIDE_H * s)], text, SETTINGS_TINT, s,
                page=Page(width=w), pressed=name == 'hide', margin=margin, ink=INK).save(name + suffix)
    first, last = BUTTONS[0], BUTTONS[-1]
    for s, suffix in ((1, ''), (2, '-2x')):
        edge_tile(s).save('edge' + suffix)
        curve(first[4], s, above=True).save(first[0] + '-head' + suffix)
        curve(last[4], s).save(last[0] + '-foot' + suffix)


if __name__ == '__main__':
    os.makedirs(base.IMG, exist_ok=True)
    for name, (source, canvas) in KDE.items():
        xpm(source, name, canvas).save(name)
    composites()
    paper()
    banner().save('banner')
    banner(2).save('banner-2x')         # for sharp screens
    tabs()
