#!/usr/bin/env python3
"""Draws the app's header, button and icon pictures into ../img/ from the artwork in vendor/
(see vendor/README.md). The results are committed, so this only needs running after changing the
artwork, and only on macOS: photos are read by way of sips and lettering is drawn by Swift.

    python3 -I art/make.py
"""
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


def lettering(text, colour, w, h, scale=1):
    """The name as w by h RGBA pixels (premultiplied), from label.swift."""
    data = subprocess.run(['swift', os.path.join(HERE, 'label.swift'), str(w), str(h), colour, text, str(scale)],
                          check=True, capture_output=True).stdout
    return [[data[(y * w + x) * 4:(y * w + x) * 4 + 4] for x in range(w)] for y in range(h)]


def tab(picture, text, tint, pressed, joined, s=1, flat_top=False, under=None):
    """A navigation tab in its own colour, like an address book's index tabs, with the
    CompuServe 3.0 cushion: the picture fills it, rounded at the outer corners inside a dark
    hairline, its edges swelling up softly (lit from the top left, shaded at the bottom right),
    the name lettered on it. Outside the corners it is transparent. Pressed in, the cushion
    turns into a dimple and the name moves a pixel and goes yellow.

    Joined (the open tab, the current page), its right side is open, the dimple flattening to
    the plain colour on the way into the strip of its colour down the page; its bottom edge
    (and its top, unless flat_top: the first tab's top stays flat) sweeps outward into the
    strip round a curve of radius RADIUS.

    Every other tab is under the page: its right end runs beneath the page's edge, which is
    drawn over it as a dark line with a shadow falling on the tab. under = (where, colour):
    where is 'above' or 'below' for the tab just above or below the open one, whose curve
    then cuts across this tab's corner in the open tab's colour, or '' for any other.
    s is the scale: a picture s times the size gives the same tab with s times the pixels.
    Returns the picture."""
    h, w = len(picture), len(picture[0])
    hex_of = lambda c: '#%02x%02x%02x' % tuple(int(round(v)) for v in c)
    line = tuple(c // 5 for c in base.rgb(tint))
    radius, swell = RADIUS * s, 7 * s          # corner radius; how far in the edges rise
    cx = w - 1 - radius                        # where the curves into the strip begin

    def inside(x, y):
        """How far (x, y) is inside the tab's own outline, in pixels; negative outside."""
        if x < radius and (y < radius or y > h - 1 - radius):
            cy = min(max(y, radius), h - 1 - radius)
            return radius - ((x - radius) ** 2 + (y - cy) ** 2) ** .5
        if not joined:
            return min(x, y, h - 1 - y)        # no right edge: it runs on under the page
        over = max(0, x - cx)
        top = y if flat_top else (over ** 2 + (y + s + radius) ** 2) ** .5 - s - radius
        return min(x, top, (over ** 2 + (h - 1 + s + radius - y) ** 2) ** .5 - s - radius)

    def page(x, y):
        """For a tab under the page: how far (x, y) is from the page's edge in tab pixels,
        positive on the tab's side."""
        d = (w - 1 - x) / s - .5
        where = under[0]
        if x > cx and ((where == 'above' and y > h - 1 - radius) or (where == 'below' and y < radius)):
            cy = h - 1 - radius if where == 'above' else radius
            curve = (radius + s - ((x - cx) ** 2 + (y - cy) ** 2) ** .5) / s
            d = curve if curve < 0 else min(d, curve)   # past the curve the open tab runs on
        return d

    def height(x, y):
        d = min(1, max(0, (inside(x, y) - .5) / swell))
        return 1 - (1 - d) ** 2                # steep at the rim, flat in the middle

    p = base.Pic(w, h, hex_of(line))
    move = s if pressed else 0
    pad = 4 * s
    words = lettering(text, 'ffff00' if pressed else 'ffffff', w - 2 * pad, h - 2 * pad, s) if text else None
    if under:
        edge = (32, 16, 16)                    # the page's edge: dark, faintly warm
        open_colour = base.rgb(under[1])
    for y in range(h):
        for x in range(w):
            d = inside(x, y) / s                # in tab pixels, so the hairline stays one wide
            if d < 0:                           # outside: fading out over a pixel, smoothly
                p.px[y][x] = line + (int(255 * max(0, 1 + d)),)
                continue
            if d < .5:
                c = line                       # the hairline
            else:
                light = (height(x + .5, y) - height(x - .5, y) + height(x, y + .5) - height(x, y - .5)) * 2.4 * s
                if pressed:
                    light = -light * .9
                if joined:                     # flat by the time it reaches the strip
                    light *= min(1, max(0, (cx - x) / (3 * radius)))
                c = picture[y][x]
                c = tuple(v + (255 - v) * light if light > 0 else v * (1 + light) for v in c)
                c = tuple(min(255, max(0, v)) for v in c)
                wx, wy = x - pad - move, y - pad - move
                if words and 0 <= wx < w - 2 * pad and 0 <= wy < h - 2 * pad:
                    r, g, b, a = words[wy][wx]
                    c = tuple(min(255, top + under_ * (255 - a) / 255) for top, under_ in zip((r, g, b), c))
                if d < 1.5:                    # soften the rounded edge into the hairline
                    f = min(1, d - .5)
                    c = tuple(l + (v - l) * f for v, l in zip(c, line))
            if under:
                e = page(x, y)
                if e < 1:                      # the page's edge, then the page itself
                    page_c = edge              # the line; past it, round a curve, the open tab
                    if e < -.5 and under[0]:
                        page_c = tuple(l + (o - l) * min(1, -e - .5) for l, o in zip(edge, open_colour))
                    c = tuple(o + (v * (1 - .55) - o) * max(0, e) for v, o in zip(c, page_c)) if e > 0 else page_c
                else:                          # the shadow it casts on the tab
                    c = tuple(v * (1 - .55 * max(0, 1 - (e - 1) / 7) ** 2) for v in c)
            p.dot(x, y, hex_of(c))
    return p


RADIUS = 10       # the curves' and outer corners' radius, in CSS pixels


def settings_tab(tint, s=1, under=('', '#000000'), w=204, h=60, edge=14):
    """The settings' tab, always pressed in, under the page like the other tabs, as three
    slices: the top and bottom (edge high) and a middle row repeated down behind the settings."""
    whole = tab([[base.rgb(tint)] * (w * s) for _ in range(h * s)], '', tint, True, False, s, under=under)
    def rows(a, b):
        p = base.Pic(w * s, b - a)
        p.px = [list(r) for r in whole.px[a:b]]
        return p
    return rows(0, edge * s), rows(30 * s, 34 * s), rows((h - edge) * s, h * s)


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
# Warm, as in the CompuServe splash screens and the Lotus Notes tabs: burgundy under the title,
# then brick, orange and gold, settling into olive, which holds to the right edge, however wide.
STOPS = ((0, '#600020'), (260, '#600020'), (430, '#902018'), (660, '#c86018'), (960, '#e0a830'),
         (1600, '#506828'), (5120, '#506828'))
DIGITS = ('#fff8d0', '#ffe070')     # the binary digits' colours by the drawer, then further out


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
                    col = int((x + (sx + .5) / 4 - left) / k)
                    row = int((y + (sy + .5) / 4 - top) / k)
                    hits += 0 <= row < 7 and 0 <= col < 5 and rows[row][col] == '1'
            if hits:
                under = p.px[y][x]
                p.px[y][x] = tuple(round(u + (c - u) * hits / 16) for u, c in zip(under[:3], colour)) + (255,)


def bits(p):
    """Binary digits streaming out of the drawer's files: small, bright and crowded where they
    leave it, then growing, spreading out and fading as they drift off to the right."""
    chance = random.Random(11)
    x = 432.0
    while x < 1900:
        t = (x - 432) / 1468
        middle = 13 + 27 * min(1, t * 3)           # up out of the drawer, then level
        spread = 6 + 36 * min(1, t * 2.6)
        height = 5 + 2 * min(1, t / .3)            # 5 pixels tall at the drawer, 7 further out
        used = []
        for _ in range(3 if t < .25 else 2 if t < .5 else 1):
            y = int(min(p.h - 9, max(2, middle + chance.uniform(-spread, spread))))
            if any(abs(y - other) < 11 for other in used):
                continue
            used.append(y)
            left = int(x + chance.uniform(0, 5))
            bright = base.rgb(DIGITS[0] if t < .2 else DIGITS[1])
            under = p.px[y + 3][left][:3]
            colour = '#%02x%02x%02x' % tuple(round(b + (u - b) * min(.85, t * 1.1)) for b, u in zip(bright, under))
            digit(p, left, y, chance.choice('01'), colour, height)
        x += 7 + 55 * t


def blend(t, a, b):
    """Colour a to colour b, smoothly, as t goes 0 to 1."""
    return '#%02x%02x%02x' % tuple(round(p + (q - p) * t) for p, q in zip(base.rgb(a), base.rgb(b)))


def banner():
    """A 5120x88 header: burgundy for the title, then a smooth gradient with an open filing drawer
    worked into it and binary digits streaming out of the files."""
    w, h = 5120, BANNER_H
    p = base.Pic(w, h, STOPS[0][1])
    for (x0, c0), (x1, c1) in zip(STOPS, STOPS[1:]):
        for x in range(x0, x1):
            for y in range(h):
                p.dot(x, y, blend((x - x0) / (x1 - x0), c0, c1))

    photo_name, box, left, width, gamma = DRAWER
    drawer = greys(photo_name, box, width, h)
    for x in range(left, left + width):
        (x0, c0), (x1, c1) = next(pair for pair in zip(STOPS, STOPS[1:]) if pair[0][0] <= x < pair[1][0])
        under = [a + (b - a) * (x - x0) / (x1 - x0) for a, b in zip(base.rgb(c0), base.rgb(c1))]
        fade = min(1, (x - left) / 60, (left + width - x) / 60)
        for y in range(h):
            v = drawer[y][x - left] ** gamma
            colour = []
            for c in under:
                lit = c * (.3 + 1.4 * v) if v < .5 else c + (255 - c) * (v - .5) * 1.7
                colour.append(min(255, max(0, round(c + (lit - c) * fade))))
            p.dot(x, y, '#%02x%02x%02x' % tuple(colour))
    bits(p)
    p.save('banner')


BUTTONS = (  # image, name ("|" breaks the line), photo, crop box (5:3), tint, gamma
    ('platter', 'Pools &|Datasets', 'platter.jpg', (0, 110, 500, 410), '#10a0a0', 1.0),
    ('dashboard', 'Performance|& Health', 'dashboard.jpg', (361, 167, 921, 503), '#d04028', .8),
    ('clock', 'Snapshot|schedule', 'clock.jpg', (0, 20, 1133, 700), '#8848c0', .75),
)
BUTTON_W, BUTTON_H, PHOTO_W = 204, 76, 120
SETTINGS_TINT = '#d4d0c8'    # the settings' tab: the warm grey of the table headers


if __name__ == '__main__':
    os.makedirs(base.IMG, exist_ok=True)
    for name, (source, canvas) in KDE.items():
        xpm(source, name, canvas).save(name)
    composites()
    paper()
    banner()
    tints = [(name, tint) for name, _, _, _, tint, _ in BUTTONS]
    for i, (name, text, source, box, tint, gamma) in enumerate(BUTTONS):
        for s, suffix in ((1, ''), (2, '-2x')):        # and twice the size, for sharp screens
            picture = tinted(source, box, tint, BUTTON_W * s, BUTTON_H * s, PHOTO_W * s, gamma)
            tab(picture, text, tint, True, True, s, flat_top=i == 0).save(name + '-on' + suffix)
            tab(picture, text, tint, False, False, s, under=('', tint)).save(name + suffix)
            for other, colour in tints:             # next to the open tab, whichever it is
                for where in ('above', 'below'):
                    tab(picture, text, tint, False, False, s, under=(where, colour)).save(
                        '%s-%s-%s%s' % (name, where, other, suffix))
        band(name + '-band', tint)
    for s, suffix in ((1, ''), (2, '-2x')):
        for piece, part in zip(settings_tab(SETTINGS_TINT, s), ('top', 'side', 'bottom')):
            piece.save('settings-' + part + suffix)
        for other, colour in tints:                 # just below the open tab
            settings_tab(SETTINGS_TINT, s, ('below', colour))[0].save('settings-top-below-%s%s' % (other, suffix))
