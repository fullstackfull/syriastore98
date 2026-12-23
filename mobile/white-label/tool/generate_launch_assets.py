#!/usr/bin/env python3
"""Render the native launch assets: layer 1 of the launch sequence.

The screen the platform shows before any Dart runs is a plain drawable, and a
splash drawable draws neither SVG nor text nor a scaled bitmap. So the first
frame is baked into one PNG per density: the mark at 118 dp and opacity 0.92 with
a band for the wordmark beneath it (layer 2, drawn by Dart, takes over at the
same place), plus Android 12's circular splash icon (the mark alone).

    python3 tool/generate_launch_assets.py                    the neutral template (no wordmark)
    python3 tool/generate_launch_assets.py --wordmark "Acme"  bake a wordmark into the band
    python3 tool/generate_launch_assets.py --config launch.json --out build/ws

Inputs (a JSON file and/or flags; a flag wins over the file; relative paths in the
file are relative to the file):

    mark                 SVG to rasterise instead of the built-in neutral mark
                         (single colour, vector paths only; needs rsvg-convert)
    wordmark             text for the band under the mark; empty = no text
    wordmark_language    OpenType language tag, default "ar" for Arabic text, else "en"
    wordmark_direction   "rtl" or "ltr"; default: rtl when the text has Arabic letters
    font                 TrueType file; default assets/fonts/Tajawal/Tajawal-ExtraBold.ttf
                         (the font the Dart layer draws the same wordmark with)
    color                #RRGGBB of the built-in mark and of the wordmark (default #FFFFFF);
                         an SVG mark keeps its own colours
    opacity              0..1, default 0.92 (the opening frame of the Dart layer)

With no input at all the output is exactly what tool/generate_template_assets.py
writes for the same files: no text, the neutral mark. The default therefore
needs only Pillow. A wordmark needs the font file (Arabic or other complex
scripts also need Pillow built with libraqm); a custom SVG needs rsvg-convert.

Output files (under --out, default the repository):
    android/app/src/main/res/drawable-{mdpi..xxxhdpi}/launch_logo.png, launch_icon.png
    ios/Runner/Assets.xcassets/LaunchImage.imageset/LaunchImage{,@2x,@3x}.png

The iOS LaunchScreen.storyboard sizes its image view from the 1x file; the tool
prints that size when it finishes.

Exit status: 0 ok, 2 bad input or a missing tool (the message says which).
"""

import argparse
import json
import os
import re
import subprocess
import sys
import tempfile

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import generate_template_assets as tpl  # noqa: E402  (shares the mark and the layout)
from PIL import Image, ImageDraw, ImageFont, features  # noqa: E402

DEFAULT_FONT = os.path.join(tpl.REPO, 'assets', 'fonts', 'Tajawal', 'Tajawal-ExtraBold.ttf')
CONFIG_KEYS = {'mark', 'wordmark', 'wordmark_language', 'wordmark_direction', 'font', 'color', 'opacity'}
ARABIC_RANGES = ((0x0600, 0x06FF), (0x0750, 0x077F), (0x08A0, 0x08FF), (0xFB50, 0xFDFF), (0xFE70, 0xFEFF))


def has_arabic(text):
    return any(low <= ord(char) <= high for char in text for low, high in ARABIC_RANGES)



class InputError(Exception):
    pass


def parse_color(text):
    match = re.fullmatch(r'#?([0-9a-fA-F]{6})', text.strip())
    if not match:
        raise InputError('color must be #RRGGBB, got %r' % text)
    value = match.group(1)
    return tuple(int(value[i:i + 2], 16) for i in (0, 2, 4))


def load_settings(args):
    settings = {'mark': None, 'wordmark': '', 'wordmark_language': None, 'wordmark_direction': None,
                'font': DEFAULT_FONT, 'color': '#FFFFFF', 'opacity': tpl.MARK_OPACITY}
    if args.config:
        try:
            with open(args.config, encoding='utf-8') as handle:
                data = json.load(handle)
        except (OSError, ValueError) as error:
            raise InputError('cannot read --config %s: %s' % (args.config, error))
        if not isinstance(data, dict):
            raise InputError('--config must hold a JSON object')
        unknown = sorted(set(data) - CONFIG_KEYS)
        if unknown:
            raise InputError('unknown key(s) in --config: %s (allowed: %s)'
                             % (', '.join(unknown), ', '.join(sorted(CONFIG_KEYS))))
        base = os.path.dirname(os.path.abspath(args.config))
        for key, value in data.items():
            if key in ('mark', 'font') and value:
                value = value if os.path.isabs(value) else os.path.join(base, value)
            settings[key] = value
    for key in CONFIG_KEYS:
        value = getattr(args, key)
        if value is not None:
            settings[key] = value
    if not isinstance(settings['wordmark'], str):
        raise InputError('wordmark must be text')
    try:
        settings['opacity'] = float(settings['opacity'])
    except (TypeError, ValueError):
        raise InputError('opacity must be a number')
    if not 0.0 <= settings['opacity'] <= 1.0:
        raise InputError('opacity must be between 0 and 1')
    settings['rgb'] = parse_color(str(settings['color']))
    direction = settings['wordmark_direction']
    if direction not in (None, 'rtl', 'ltr'):
        raise InputError('wordmark_direction must be "rtl" or "ltr"')
    text = settings['wordmark']
    if direction is None:
        settings['wordmark_direction'] = 'rtl' if has_arabic(text) else 'ltr'
    if settings['wordmark_language'] is None:
        settings['wordmark_language'] = 'ar' if has_arabic(text) else 'en'
    return settings


def mark_from_svg(svg, side, opacity):
    """Rasterise `svg` with rsvg-convert to fit a side x side box, centred."""
    if not os.path.isfile(svg):
        raise InputError('mark file not found: %s' % svg)
    with tempfile.TemporaryDirectory() as tmp:
        out = os.path.join(tmp, 'mark.png')
        try:
            subprocess.run(['rsvg-convert', '-w', str(side), '-h', str(side), '-a', '-b', 'none', svg, '-o', out],
                           check=True, capture_output=True)
        except FileNotFoundError:
            raise InputError('rsvg-convert is needed to rasterise a custom mark '
                             '(apt install librsvg2-bin); omit --mark to use the built-in mark')
        except subprocess.CalledProcessError as error:
            raise InputError('rsvg-convert failed on %s: %s' % (svg, error.stderr.decode('utf-8', 'replace').strip()))
        raster = Image.open(out).convert('RGBA')
    layer = Image.new('RGBA', (side, side), (0, 0, 0, 0))
    layer.alpha_composite(raster, ((side - raster.width) // 2, (side - raster.height) // 2))
    table = [int(round(v * opacity)) for v in range(256)]
    layer.putalpha(layer.getchannel('A').point(table))
    return layer


def mark_layer(settings, side):
    if settings['mark']:
        return mark_from_svg(settings['mark'], side, settings['opacity'])
    return tpl.mark_layer(side, settings['opacity'], settings['rgb'])


def wordmark_layer(settings, scale):
    """The wordmark as a tight RGBA image, or None when there is no text."""
    text = settings['wordmark'].strip()
    if not text:
        return None
    font_path = settings['font']
    if not os.path.isfile(font_path):
        raise InputError('font not found: %s' % font_path)
    font = ImageFont.truetype(font_path, int(round(tpl.BAND_DP * scale)))
    if features.check('raqm'):
        shaping = {'direction': settings['wordmark_direction'], 'language': settings['wordmark_language']}
    elif settings['wordmark_direction'] == 'ltr' and text.isascii():
        shaping = {}
    else:
        raise InputError('this text needs complex shaping, which needs Pillow built with libraqm '
                         '(pip install --upgrade Pillow; apt install libraqm0)')
    scratch = ImageDraw.Draw(Image.new('RGBA', (1, 1)))
    left, top, right, bottom = scratch.textbbox((0, 0), text, font=font, anchor='lt', **shaping)
    image = Image.new('RGBA', (right - left, bottom - top), (0, 0, 0, 0))
    ImageDraw.Draw(image).text((-left, -top), text, font=font, fill=settings['rgb'] + (255,),
                               anchor='lt', **shaping)
    return image


def launch_logo(settings, scale):
    side = int(round(tpl.MARK_DP * scale))
    mark = mark_layer(settings, side)
    text = wordmark_layer(settings, scale)
    gap = int(round(tpl.BAND_GAP_DP * scale))
    band = int(round(tpl.BAND_DP * scale))
    width = max(side, text.width if text else 0)
    height = side + gap + max(band, text.height if text else 0)
    canvas = Image.new('RGBA', (width, height), (0, 0, 0, 0))
    canvas.alpha_composite(mark, ((width - side) // 2, 0))
    if text:
        canvas.alpha_composite(text, ((width - text.width) // 2, side + gap))
    return canvas


def launch_icon(settings, scale):
    side = int(round(tpl.ICON_CANVAS_DP * scale))
    box = int(round(tpl.ICON_MARK_DP * scale))
    canvas = Image.new('RGBA', (side, side), (0, 0, 0, 0))
    canvas.alpha_composite(mark_layer(settings, box), ((side - box) // 2, (side - box) // 2))
    return canvas


def write(image, root, relative):
    target = os.path.join(root, *relative.split('/'))
    os.makedirs(os.path.dirname(target), exist_ok=True)
    tpl.png_bytes_path(image, target)
    print('%s  %dx%d' % (relative, image.width, image.height))


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.split('\n\n')[0])
    parser.add_argument('--config', help='JSON file with the inputs listed in the module help')
    parser.add_argument('--mark', help='SVG mark to rasterise instead of the built-in one')
    parser.add_argument('--wordmark', help='text baked into the band under the mark')
    parser.add_argument('--wordmark-language', dest='wordmark_language', help='OpenType language tag')
    parser.add_argument('--wordmark-direction', dest='wordmark_direction', choices=['rtl', 'ltr'])
    parser.add_argument('--font', help='TrueType file for the wordmark')
    parser.add_argument('--color', help='#RRGGBB of the built-in mark and the wordmark')
    parser.add_argument('--opacity', help='0..1, default %s' % tpl.MARK_OPACITY)
    parser.add_argument('--out', default=tpl.REPO, help='root directory to write (default: the repository)')
    args = parser.parse_args(argv)
    try:
        settings = load_settings(args)
        res = 'android/app/src/main/res'
        for bucket, scale in tpl.ANDROID_DENSITIES.items():
            write(launch_logo(settings, scale), args.out, '%s/drawable-%s/launch_logo.png' % (res, bucket))
            write(launch_icon(settings, scale), args.out, '%s/drawable-%s/launch_icon.png' % (res, bucket))
        first = None
        for name, scale in tpl.IOS_LAUNCH_SCALES.items():
            image = launch_logo(settings, scale)
            first = first or image.size
            write(image, args.out, 'ios/Runner/Assets.xcassets/LaunchImage.imageset/' + name)
    except InputError as error:
        sys.stderr.write('generate_launch_assets.py: %s\n' % error)
        return 2
    print('LaunchScreen.storyboard: size the LaunchImage image view %dx%d (the 1x file).' % first)
    return 0


if __name__ == '__main__':
    sys.exit(main())
