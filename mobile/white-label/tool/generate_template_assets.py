#!/usr/bin/env python3
"""Render the neutral, project-owned art of the white-label template.

The template must carry no artwork of any real shop (owner directive D-023,
docs/architecture/TEMPLATE-CONTRACT.md section 6). Everything this script
writes is drawn from the vector primitives below, belongs to this project and is
released under CC0 1.0. A merchant replaces any of it through the asset bundle;
whatever the merchant omits keeps this neutral art.

    python3 tool/generate_template_assets.py             write into the repository
    python3 tool/generate_template_assets.py --out DIR   write the same tree under DIR
    python3 tool/generate_template_assets.py --check     compare the tree with a fresh render
    python3 tool/generate_template_assets.py --list      print every output and its size

Properties, each of them checked by test/native/template_assets_test.dart:

* Pillow only. No fonts, no text in any image, no network, no other tool. The
  launch mark and its accent are also written as SVG from the very same paths.
* Deterministic: two runs write byte-identical files (fixed supersampling, fixed
  curve flattening, pure IEEE arithmetic, a fixed PNG encoder setting and no
  metadata chunks, so no timestamp, tool name or author ends up in a file).
* Every size is rendered from the vector at that size; no bitmap is ever scaled.

Exit status: 0 ok, 1 the tree differs from a fresh render (--check), 2 Pillow is
missing or the arguments are wrong.
"""

import argparse
import os
import sys
import tempfile

try:
    from PIL import Image, ImageChops, ImageDraw
except ImportError:  # pragma: no cover - exercised only where Pillow is absent
    sys.stderr.write('generate_template_assets.py needs Pillow (pip install Pillow)\n')
    sys.exit(2)

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

# --------------------------------------------------------------------------- palette
# Deliberately plain: an indigo family, one warm accent, white. No brand colour.
WHITE = (255, 255, 255)
PRIMARY = (57, 73, 171)    # #3949AB
DARK = (26, 35, 126)       # #1A237E
TINT = (197, 202, 233)     # #C5CAE9
PALE = (232, 234, 246)     # #E8EAF6
ACCENT = (255, 160, 0)     # #FFA000
ACCENT_DARK = (245, 124, 0)  # #F57C00

# Frame one of the launch sequence: the platform draws the mark at this size and
# opacity, and the Dart layer takes over at the same place (see the launch
# transition widget). Kept identical to the values that widget uses.
MARK_DP = 118          # mark box, dp
MARK_OPACITY = 0.92
BAND_GAP_DP = 16       # gap between the mark and the (optional) wordmark band
BAND_DP = 24           # height reserved for the wordmark layer 2 draws beneath
ICON_CANVAS_DP = 240   # Android 12 splash icon canvas
ICON_MARK_DP = 112     # mark box inside it; the system masks the canvas to a circle

ANDROID_DENSITIES = {'mdpi': 1.0, 'hdpi': 1.5, 'xhdpi': 2.0, 'xxhdpi': 3.0, 'xxxhdpi': 4.0}
LAUNCHER_PX = {'mdpi': 48, 'hdpi': 72, 'xhdpi': 96, 'xxhdpi': 144, 'xxxhdpi': 192}
# The adaptive icon's foreground is a 108dp canvas of which the launcher shows
# about the central 72dp and guarantees the inner 66dp. The mark is drawn at the
# size it has in the legacy 48dp icon (0.58 of it), measured against that
# visible 72dp: 0.58 * 72 / 108 = 0.387 of the canvas, comfortably inside the
# safe zone. One file per density, transparent outside the mark (P3-6).
ADAPTIVE_FOREGROUND_PX = {'mdpi': 108, 'hdpi': 162, 'xhdpi': 216,
                          'xxhdpi': 324, 'xxxhdpi': 432}
ADAPTIVE_MARK_FRACTION = 0.387
NOTIFICATION_PX = {'mdpi': 24, 'hdpi': 36, 'xhdpi': 48, 'xxhdpi': 72, 'xxxhdpi': 96}
IOS_LAUNCH_SCALES = {'LaunchImage.png': 1, 'LaunchImage@2x.png': 2, 'LaunchImage@3x.png': 3}

# The 21 files AppIcon.appiconset/Contents.json names (size in points x scale).
IOS_ICON_PX = {
    'Icon-App-20x20@1x.png': 20, 'Icon-App-20x20@2x.png': 40, 'Icon-App-20x20@3x.png': 60,
    'Icon-App-29x29@1x.png': 29, 'Icon-App-29x29@2x.png': 58, 'Icon-App-29x29@3x.png': 87,
    'Icon-App-40x40@1x.png': 40, 'Icon-App-40x40@2x.png': 80, 'Icon-App-40x40@3x.png': 120,
    'Icon-App-50x50@1x.png': 50, 'Icon-App-50x50@2x.png': 100,
    'Icon-App-57x57@1x.png': 57, 'Icon-App-57x57@2x.png': 114,
    'Icon-App-60x60@2x.png': 120, 'Icon-App-60x60@3x.png': 180,
    'Icon-App-72x72@1x.png': 72, 'Icon-App-72x72@2x.png': 144,
    'Icon-App-76x76@1x.png': 76, 'Icon-App-76x76@2x.png': 152,
    'Icon-App-83.5x83.5@2x.png': 167,
    'Icon-App-1024x1024@1x.png': 1024,
}

# --------------------------------------------------------------------------- vector kit
KAPPA = 0.5522847498307936  # cubic Bezier circle constant
BOX_FILTER = getattr(Image, 'Resampling', Image).BOX


def rrect(x, y, w, h, r):
    """Rounded rectangle path."""
    r = min(r, w / 2.0, h / 2.0)
    k = KAPPA * r
    return [
        ('M', x + r, y), ('L', x + w - r, y),
        ('C', x + w - r + k, y, x + w, y + r - k, x + w, y + r), ('L', x + w, y + h - r),
        ('C', x + w, y + h - r + k, x + w - r + k, y + h, x + w - r, y + h), ('L', x + r, y + h),
        ('C', x + r - k, y + h, x, y + h - r + k, x, y + h - r), ('L', x, y + r),
        ('C', x, y + r - k, x + r - k, y, x + r, y), ('Z',),
    ]


def circle(cx, cy, r):
    k = KAPPA * r
    return [
        ('M', cx + r, cy),
        ('C', cx + r, cy + k, cx + k, cy + r, cx, cy + r),
        ('C', cx - k, cy + r, cx - r, cy + k, cx - r, cy),
        ('C', cx - r, cy - k, cx - k, cy - r, cx, cy - r),
        ('C', cx + k, cy - r, cx + r, cy - k, cx + r, cy), ('Z',),
    ]


def poly(points):
    cmds = [('M',) + tuple(points[0])]
    cmds += [('L',) + tuple(p) for p in points[1:]]
    cmds.append(('Z',))
    return cmds


def segment(p, q, width):
    """A straight bar of the given width from p to q (square ends)."""
    dx, dy = q[0] - p[0], q[1] - p[1]
    length = (dx * dx + dy * dy) ** 0.5
    nx, ny = -dy / length * width / 2.0, dx / length * width / 2.0
    return poly([(p[0] + nx, p[1] + ny), (q[0] + nx, q[1] + ny),
                 (q[0] - nx, q[1] - ny), (p[0] - nx, p[1] - ny)])


class Shape:
    """One filled path (any number of sub-paths, even-odd), flat colour."""

    def __init__(self, cmds, fill=WHITE, opacity=1.0):
        self.cmds = cmds
        self.fill = fill
        self.opacity = opacity


def flatten(cmds, steps=24):
    """Sub-paths as point lists; cubic curves in a fixed number of steps."""
    subpaths, current, pos = [], [], (0.0, 0.0)
    for cmd in cmds:
        op = cmd[0]
        if op == 'M':
            if current:
                subpaths.append(current)
            pos = (cmd[1], cmd[2])
            current = [pos]
        elif op == 'L':
            pos = (cmd[1], cmd[2])
            current.append(pos)
        elif op == 'C':
            x0, y0 = pos
            x1, y1, x2, y2, x3, y3 = cmd[1:]
            for i in range(1, steps + 1):
                t = i / float(steps)
                u = 1.0 - t
                a, b, c, d = u * u * u, 3 * u * u * t, 3 * u * t * t, t * t * t
                current.append((a * x0 + b * x1 + c * x2 + d * x3,
                                a * y0 + b * y1 + c * y2 + d * y3))
            pos = (x3, y3)
        elif op == 'Z':
            if current:
                subpaths.append(current)
            current = []
    if current:
        subpaths.append(current)
    return subpaths


def fmt(value):
    text = ('%.3f' % value).rstrip('0').rstrip('.')
    return '0' if text in ('-0', '') else text


def path_data(cmds):
    return ' '.join(' '.join([cmd[0]] + [fmt(v) for v in cmd[1:]]) for cmd in cmds)


class Fit:
    """Maps a design box (vw x vh) into a pixel rectangle, uniformly, centred."""

    def __init__(self, vw, vh, x, y, w, h):
        scale = min(w / float(vw), h / float(vh))
        self.s = scale
        self.tx = x + (w - vw * scale) / 2.0
        self.ty = y + (h - vh * scale) / 2.0


def supersample_for(width, height):
    side = max(width, height)
    if side <= 128:
        return 8
    if side <= 1100:
        return 4
    return 2


def shape_mask(shape, fit, width, height):
    """Antialiased coverage mask (mode L, final size) of one shape."""
    ss = supersample_for(width, height)
    mask = None
    for pts in flatten(shape.cmds):
        if len(pts) < 3:
            continue
        scaled = [((x * fit.s + fit.tx) * ss, (y * fit.s + fit.ty) * ss) for x, y in pts]
        layer = Image.new('L', (width * ss, height * ss), 0)
        ImageDraw.Draw(layer).polygon(scaled, fill=255)
        mask = layer if mask is None else ImageChops.difference(mask, layer)
    if mask is None:
        return Image.new('L', (width, height), 0)
    return mask.resize((width, height), BOX_FILTER)


def paint_mask(canvas, mask, color, opacity):
    if opacity < 1.0:
        mask = mask.point([int(round(v * opacity)) for v in range(256)])
    paint = Image.new('RGBA', canvas.size, color + (255,))
    paint.putalpha(mask)
    canvas.alpha_composite(paint)


def draw(canvas, shapes, fit):
    """Paint shapes (design units) onto an RGBA canvas through `fit`, in order."""
    width, height = canvas.size
    for shape in shapes:
        paint_mask(canvas, shape_mask(shape, fit, width, height), shape.fill, shape.opacity)


def draw_union(canvas, shapes, fit, opacity):
    """Paint same-coloured shapes as ONE layer: where they overlap the pixel is
    covered once, so a translucent mark has no brighter seam at its joints."""
    width, height = canvas.size
    union = Image.new('L', (width, height), 0)
    for shape in shapes:
        union = ImageChops.lighter(union, shape_mask(shape, fit, width, height))
    paint_mask(canvas, union, shapes[0].fill, opacity)


def blank(width, height, color=None):
    return Image.new('RGBA', (width, height), (color + (255,)) if color else (0, 0, 0, 0))


# --------------------------------------------------------------------------- the marks
# The launch / logo mark: a shopping bag (tapered body, arched handle, a fold
# slit) in a 100 x 100 design box. Both shapes are single-colour; the SVG uses the
# same paths.
MARK_BOX = (100, 100)


def _tapered_body(top_l, top_r, bot_l, bot_r, y_top, y_bot, r):
    k = KAPPA * r * 0.5
    return [
        ('M', top_l, y_top), ('L', top_r, y_top), ('L', bot_r, y_bot - r),
        ('C', bot_r, y_bot - r + k, bot_r - r * 0.35, y_bot, bot_r - r, y_bot),
        ('L', bot_l + r, y_bot),
        ('C', bot_l + r * 0.35, y_bot, bot_l, y_bot - r + k, bot_l, y_bot - r), ('Z',),
    ]


_HANDLE = [
    ('M', 31, 40), ('C', 31, 14, 39, 3, 50, 3), ('C', 61, 3, 69, 14, 69, 40), ('L', 59, 40),
    ('C', 59, 22, 56, 12, 50, 12), ('C', 44, 12, 41, 22, 41, 40), ('Z',),
]
# even-odd: the thin rounded slit is a hole in the body
_BODY = _tapered_body(14, 86, 4, 96, 34, 100, 11) + rrect(20, 46, 60, 4.5, 2.25)


def mark(fill=WHITE, opacity=1.0):
    return [Shape(_HANDLE, fill, opacity), Shape(_BODY, fill, opacity)]


# The accent that rides beside the mark on the launch screen: a four-point star.
SPARKLE_BOX = (48, 48)
_SPARKLE = [
    ('M', 24, 0), ('C', 25.5, 13, 35, 22.5, 48, 24), ('C', 35, 25.5, 25.5, 35, 24, 48),
    ('C', 22.5, 35, 13, 25.5, 0, 24), ('C', 13, 22.5, 22.5, 13, 24, 0), ('Z',),
]

# The notification glyph: a bell, white on transparent, in a 96 x 96 box.
BELL_BOX = (96, 96)
_BELL = [
    ('M', 48, 14), ('C', 31, 14, 22, 27, 22, 43), ('L', 22, 56), ('C', 22, 62, 18, 66, 12, 72),
    ('L', 12, 76), ('L', 84, 76), ('L', 84, 72), ('C', 78, 66, 74, 62, 74, 56), ('L', 74, 43),
    ('C', 74, 27, 65, 14, 48, 14), ('Z',),
]
_CLAPPER = [
    ('M', 36, 82), ('L', 60, 82), ('C', 60, 89, 54.6, 94, 48, 94), ('C', 41.4, 94, 36, 89, 36, 82), ('Z',),
]
_KNOB = circle(48, 9, 6)


def bell():
    return [Shape(_BELL), Shape(_CLAPPER), Shape(_KNOB)]


def svg_document(box, shapes, note):
    """A single-colour vector document drawn from the very paths the PNGs use."""
    lines = ['<?xml version="1.0" encoding="UTF-8"?>',
             '<!-- %s Project-owned, CC0 1.0. Generated by tool/generate_template_assets.py. -->' % note,
             '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%d" height="%d">'
             % (box[0], box[1], box[0], box[1])]
    for shape in shapes:
        lines.append('  <path fill="#FFFFFF" fill-rule="evenodd" d="%s"/>' % path_data(shape.cmds))
    lines.append('</svg>')
    return '\n'.join(lines) + '\n'


# --------------------------------------------------------------------------- renderers
def render_tile(size):
    """Launcher icon: flat primary square, white bag centred (opaque, no alpha)."""
    canvas = blank(size, size, PRIMARY)
    box = size * 0.58
    off = (size - box) / 2.0
    draw(canvas, mark(), Fit(*MARK_BOX, off, off, box, box))
    return canvas.convert('RGB')


def render_adaptive_foreground(size):
    """Adaptive icon foreground: the white mark on transparent, inside the
    108dp safe zone. The background is a colour resource, not a bitmap, so one
    merchant value changes it (P3-6)."""
    canvas = blank(size, size)
    box = size * ADAPTIVE_MARK_FRACTION
    off = (size - box) / 2.0
    draw(canvas, mark(), Fit(*MARK_BOX, off, off, box, box))
    return canvas


def render_logo_color(size):
    """In-app logo: rounded primary badge with the white bag, on transparent."""
    canvas = blank(size, size)
    pad = size * 0.109375
    side = size - 2 * pad
    badge = Fit(1, 1, pad, pad, side, side)
    draw(canvas, [Shape(rrect(0, 0, 1, 1, 0.24), PRIMARY)], badge)
    box = side * 0.58
    off = (size - box) / 2.0
    draw(canvas, mark(), Fit(*MARK_BOX, off, off, box, box))
    return canvas


def render_logo_white(size):
    canvas = blank(size, size)
    box = size * 0.66
    off = (size - box) / 2.0
    draw(canvas, mark(), Fit(*MARK_BOX, off, off, box, box))
    return canvas


def render_notification(size):
    canvas = blank(size, size)
    draw(canvas, bell(), Fit(*BELL_BOX, 0, 0, size, size))
    return canvas


def launch_logo_size(scale):
    return (int(round(MARK_DP * scale)),
            int(round((MARK_DP + BAND_GAP_DP + BAND_DP) * scale)))


def mark_layer(side, opacity=1.0, fill=WHITE):
    """The built-in mark alone on a transparent side x side square, drawn as one
    layer at `opacity`. tool/generate_launch_assets.py composes the same layer
    with an optional wordmark, so both tools draw the identical mark."""
    layer = blank(side, side)
    draw_union(layer, mark(fill), Fit(*MARK_BOX, 0, 0, side, side), opacity)
    return layer


def render_launch_logo(scale):
    """Frame one: the mark at MARK_DP and MARK_OPACITY at the top of a canvas that
    also reserves the wordmark band beneath it. The platform centres the whole
    bitmap, so the mark sits where layer 2 expects it; the band stays empty (the
    template draws no text in any image)."""
    width, height = launch_logo_size(scale)
    canvas = blank(width, height)
    canvas.alpha_composite(mark_layer(width, MARK_OPACITY), (0, 0))
    return canvas


def render_launch_icon(scale):
    """Android 12 splash icon: the mark alone, centred on the 240 dp canvas."""
    side = int(round(ICON_CANVAS_DP * scale))
    box = int(round(ICON_MARK_DP * scale))
    off = (side - box) // 2
    canvas = blank(side, side)
    canvas.alpha_composite(mark_layer(box, MARK_OPACITY), (off, off))
    return canvas


# Onboarding: three flat spot illustrations (browse, check out, delivery) in the
# template palette, 512 x 512, transparent background, no text.
def _onboarding_blob():
    return [Shape(circle(256, 262, 206), PALE), Shape(circle(404, 118, 40), TINT, 1.0)]


def render_onboarding_one():
    shapes = _onboarding_blob()
    shapes.append(Shape(rrect(166, 66, 180, 348, 30), DARK))
    shapes.append(Shape(rrect(178, 90, 156, 300, 18), WHITE))
    shapes.append(Shape(rrect(192, 104, 128, 24, 12), PALE))
    shapes.append(Shape(circle(207, 116, 5), TINT))
    for cx, cy in ((192, 146), (262, 146), (192, 238), (262, 238)):
        shapes.append(Shape(rrect(cx, cy, 62, 84, 10), PALE))
        shapes.append(Shape(rrect(cx + 6, cy + 6, 50, 42, 8), TINT))
        shapes.append(Shape(rrect(cx + 6, cy + 56, 40, 7, 3.5), PRIMARY))
        shapes.append(Shape(rrect(cx + 6, cy + 68, 26, 6, 3), TINT))
    shapes.append(Shape(rrect(192, 330, 128, 40, 14), PRIMARY))
    shapes.append(Shape(rrect(214, 346, 84, 8, 4), WHITE))
    # magnifier: ring (even-odd hole), tinted lens, handle
    shapes.append(Shape(segment((372, 372), (428, 428), 20), ACCENT))
    shapes.append(Shape(circle(428, 428, 10), ACCENT))
    shapes.append(Shape(circle(334, 334, 58) + circle(334, 334, 42), PRIMARY))
    shapes.append(Shape(circle(334, 334, 42), WHITE, 0.4))
    shapes.append(Shape(circle(110, 150, 9), ACCENT))
    shapes.append(Shape(circle(404, 214, 6), PRIMARY))
    shapes.append(Shape(circle(112, 332, 6), TINT))
    return shapes


def render_onboarding_two():
    shapes = _onboarding_blob()
    shapes.append(Shape(rrect(150, 214, 212, 188, 30), PRIMARY))
    shapes.append(Shape([
        ('M', 196, 220), ('C', 196, 130, 226, 98, 256, 98), ('C', 286, 98, 316, 130, 316, 220),
        ('L', 292, 220), ('C', 292, 150, 276, 122, 256, 122), ('C', 236, 122, 220, 150, 220, 220), ('Z',),
    ], DARK))
    shapes.append(Shape(circle(256, 312, 56), WHITE))
    for a, b in (((228, 310), (248, 332)), ((248, 332), (288, 286))):
        shapes.append(Shape(segment(a, b, 17), ACCENT))
    for c in ((228, 310), (248, 332), (288, 286)):
        shapes.append(Shape(circle(c[0], c[1], 8.5), ACCENT))
    shapes.append(Shape(circle(404, 190, 38), ACCENT))
    shapes.append(Shape(circle(404, 190, 25), ACCENT_DARK))
    shapes.append(Shape(rrect(398, 174, 12, 32, 6), WHITE))
    shapes.append(Shape(rrect(100, 176, 76, 44, 12), WHITE))
    shapes.append(Shape(rrect(110, 188, 40, 8, 4), TINT))
    shapes.append(Shape(rrect(110, 203, 26, 7, 3.5), PRIMARY))
    shapes.append(Shape(circle(120, 360, 8), TINT))
    shapes.append(Shape(circle(398, 346, 7), PRIMARY))
    return shapes


def render_onboarding_three():
    shapes = _onboarding_blob()
    # location pin (teardrop with a hole) over the parcel
    pin = [
        ('M', 256, 198), ('C', 232, 168, 210, 150, 210, 124), ('C', 210, 98, 231, 78, 256, 78),
        ('C', 281, 78, 302, 98, 302, 124), ('C', 302, 150, 280, 168, 256, 198), ('Z',),
    ] + circle(256, 124, 18)
    shapes.append(Shape(rrect(136, 212, 240, 52, 14), DARK))
    shapes.append(Shape(rrect(150, 256, 212, 148, 14), PRIMARY))
    shapes.append(Shape(rrect(238, 212, 36, 192, 4), TINT))
    shapes.append(Shape(rrect(176, 304, 40, 8, 4), TINT))
    shapes.append(Shape(rrect(176, 320, 26, 7, 3.5), PALE))
    shapes.append(Shape(pin, ACCENT))
    shapes.append(Shape(rrect(64, 262, 54, 11, 5.5), TINT))
    shapes.append(Shape(rrect(84, 292, 38, 11, 5.5), TINT))
    shapes.append(Shape(rrect(58, 322, 62, 11, 5.5), TINT))
    for cx, cy, r, color in ((414, 300, 7, TINT), (434, 274, 5, TINT), (396, 340, 6, PRIMARY),
                             (120, 120, 8, ACCENT), (398, 410, 9, TINT)):
        shapes.append(Shape(circle(cx, cy, r), color))
    return shapes


def render_onboarding(fn):
    canvas = blank(512, 512)
    draw(canvas, fn(), Fit(512, 512, 0, 0, 512, 512))
    return canvas


# --------------------------------------------------------------------------- registry
class Output:
    def __init__(self, path, size, render):
        self.path = path        # repository-relative, forward slashes
        self.size = size        # (w, h) for PNG, None for text
        self.render = render    # () -> PIL.Image | str


def outputs():
    items = []
    res = 'android/app/src/main/res'

    # in-app logos: the names lib/utill/images.dart resolves keep their file names
    for name in ('logo.png', 'logo_splash.png', 'logo_with_name.png'):
        items.append(Output('assets/images/' + name, (512, 512), lambda: render_logo_color(512)))
    items.append(Output('assets/images/logo_with_name_white.png', (512, 512),
                        lambda: render_logo_white(512)))

    # Android launcher icons (legacy bitmaps; opaque) and a by-name copy under
    # `launcher_icon`. Nothing in the tree resolves that second name since
    # D-044 removed awesome_notifications, which did; it is kept because the
    # generator's `launcher_icon_android` slot writes a merchant's icon to both
    # names, and narrowing that slot is a contract change of its own
    # (OPEN-ISSUES, with the zero-reference evidence).
    for bucket, px in LAUNCHER_PX.items():
        for name in ('ic_launcher.png', 'launcher_icon.png'):
            items.append(Output('%s/mipmap-%s/%s' % (res, bucket, name), (px, px),
                                lambda px=px: render_tile(px)))

    # Android adaptive-icon foreground: transparent, one file per density.
    for bucket, px in ADAPTIVE_FOREGROUND_PX.items():
        items.append(Output('%s/mipmap-%s/ic_launcher_foreground.png' % (res, bucket), (px, px),
                            lambda px=px: render_adaptive_foreground(px)))

    # Android notification icon: white on transparent, one file per density.
    for bucket, px in NOTIFICATION_PX.items():
        items.append(Output('%s/drawable-%s/notification_icon.png' % (res, bucket), (px, px),
                            lambda px=px: render_notification(px)))

    # Android splash drawables.
    for bucket, scale in ANDROID_DENSITIES.items():
        items.append(Output('%s/drawable-%s/launch_logo.png' % (res, bucket), launch_logo_size(scale),
                            lambda scale=scale: render_launch_logo(scale)))
        side = int(round(ICON_CANVAS_DP * scale))
        items.append(Output('%s/drawable-%s/launch_icon.png' % (res, bucket), (side, side),
                            lambda scale=scale: render_launch_icon(scale)))

    # iOS app icons (21 files, no alpha) and the launch image set.
    appicon = 'ios/Runner/Assets.xcassets/AppIcon.appiconset/'
    for name, px in IOS_ICON_PX.items():
        items.append(Output(appicon + name, (px, px), lambda px=px: render_tile(px)))
    launch = 'ios/Runner/Assets.xcassets/LaunchImage.imageset/'
    for name, scale in IOS_LAUNCH_SCALES.items():
        items.append(Output(launch + name, launch_logo_size(scale),
                            lambda scale=scale: render_launch_logo(scale)))

    # In-app launch mark and accent (vector).
    items.append(Output('assets/launch/butterfly_mono_white.svg', None, lambda: svg_document(
        MARK_BOX, mark(), 'Neutral launch mark (shopping bag), single colour white.')))
    items.append(Output('assets/launch/sparkle.svg', None, lambda: svg_document(
        SPARKLE_BOX, [Shape(_SPARKLE)], 'Neutral launch accent (four-point star), single colour white.')))

    # Onboarding slides.
    for name, fn in (('one', render_onboarding_one), ('two', render_onboarding_two),
                     ('three', render_onboarding_three)):
        items.append(Output('assets/images/onboarding_image_%s.png' % name, (512, 512),
                            lambda fn=fn: render_onboarding(fn)))
    return items


# --------------------------------------------------------------------------- io
def png_bytes_path(image, path):
    # A fixed encoder setting and no ancillary chunks: byte-identical output.
    image.save(path, format='PNG', optimize=False, compress_level=9)


def write_tree(root):
    written = []
    for item in outputs():
        target = os.path.join(root, *item.path.split('/'))
        os.makedirs(os.path.dirname(target), exist_ok=True)
        result = item.render()
        if item.size is None:
            with open(target, 'w', encoding='utf-8', newline='\n') as handle:
                handle.write(result)
        else:
            if result.size != item.size:
                raise SystemExit('internal error: %s rendered %s, expected %s'
                                 % (item.path, result.size, item.size))
            png_bytes_path(result, target)
        written.append(item.path)
    return written


def pixel_difference(a, b):
    """Largest per-channel difference between two images of the same size."""
    if a.size != b.size:
        return 255
    diff = ImageChops.difference(a.convert('RGBA'), b.convert('RGBA'))
    return max(high for _, high in diff.getextrema())


def check_tree(root, tolerance):
    """Compare the tree under `root` with a fresh render. Returns problem lines."""
    problems = []
    with tempfile.TemporaryDirectory() as tmp:
        write_tree(tmp)
        for item in outputs():
            fresh = os.path.join(tmp, *item.path.split('/'))
            actual = os.path.join(root, *item.path.split('/'))
            if not os.path.isfile(actual):
                problems.append('missing: ' + item.path)
            elif item.size is None:
                if open(fresh, 'rb').read() != open(actual, 'rb').read():
                    problems.append('differs: ' + item.path)
            else:
                with Image.open(fresh) as want, Image.open(actual) as have:
                    if have.size != want.size:
                        problems.append('size %s, expected %s: %s' % (have.size, want.size, item.path))
                    elif (have.mode == 'RGB') != (want.mode == 'RGB'):
                        problems.append('alpha channel differs: ' + item.path)
                    elif pixel_difference(want, have) > tolerance:
                        problems.append('pixels differ: ' + item.path)
    return problems


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.split('\n\n')[0])
    parser.add_argument('--out', default=REPO, help='root directory to write (default: the repository)')
    parser.add_argument('--check', action='store_true',
                        help='do not write; compare the tree under --out with a fresh render')
    parser.add_argument('--tolerance', type=int, default=2,
                        help='largest per-channel difference --check accepts (default 2: other Pillow versions antialias slightly differently)')
    parser.add_argument('--list', action='store_true', help='print every output path and size')
    args = parser.parse_args(argv)

    if args.list:
        for item in outputs():
            size = '%dx%d' % item.size if item.size else 'svg'
            print('%-9s %s' % (size, item.path))
        return 0
    if args.check:
        problems = check_tree(args.out, args.tolerance)
        for line in problems:
            print(line)
        print('template assets: %s' % ('OK' if not problems else '%d problem(s)' % len(problems)))
        return 1 if problems else 0
    written = write_tree(args.out)
    print('wrote %d files under %s' % (len(written), args.out))
    return 0


if __name__ == '__main__':
    sys.exit(main())
