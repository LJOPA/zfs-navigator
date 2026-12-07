"""A small PNG writer and drawing helpers."""
import os
import struct
import zlib

IMG = 'img'

FONT = {  # 5x7: the banner's binary digits
    '0': '01110 10011 10101 10101 11001 10001 01110', '1': '00100 01100 00100 00100 00100 00100 01110',
}
SMALL = {'0': '111 101 101 101 111', '1': '010 110 010 010 111'}     # 3x5


def rgb(s):
    return tuple(int(s[i:i + 2], 16) for i in (1, 3, 5))


class Pic:
    def __init__(self, w, h, bg=None):
        self.w, self.h = w, h
        self.px = [[rgb(bg) + (255,) if bg else (0, 0, 0, 0) for _ in range(w)] for _ in range(h)]

    def dot(self, x, y, c):
        if 0 <= x < self.w and 0 <= y < self.h:
            self.px[y][x] = rgb(c) + (255,)

    def rect(self, x, y, w, h, c, edge=None):
        for j in range(y, y + h):
            for i in range(x, x + w):
                self.dot(i, j, edge if edge and (i in (x, x + w - 1) or j in (y, y + h - 1)) else c)

    def text(self, x, y, s, c='#000000', scale=1, small=False):
        for ch in s:
            for row, bits in enumerate((SMALL if small else FONT)[ch].split()):
                for col, bit in enumerate(bits):
                    if bit == '1':
                        self.rect(x + col * scale, y + row * scale, scale, scale, c)
            x += (4 if small else 6) * scale

    def save(self, name):
        raw = b''.join(b'\0' + b''.join(bytes(p) for p in row) for row in self.px)

        def chunk(tag, data):
            return struct.pack('>I', len(data)) + tag + data + struct.pack('>I', zlib.crc32(tag + data))
        with open(os.path.join(IMG, name + '.png'), 'wb') as f:
            f.write(b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', self.w, self.h, 8, 6, 0, 0, 0))
                    + chunk(b'IDAT', zlib.compress(raw, 9)) + chunk(b'IEND', b''))
