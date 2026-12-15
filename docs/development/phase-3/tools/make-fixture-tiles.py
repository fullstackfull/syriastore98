#!/usr/bin/env python3
"""
PHASE 03 -- THE FIXTURE TILE GENERATOR, committed so a fixture image is reproducible.

    python3 docs/development/phase-3/tools/make-fixture-tiles.py --store p3fixt-no-theme

WHY THIS EXISTS. `seed-storefront-fixture.php` stages committed PNGs from
`docs/development/phase-3/fixtures/media/by-slug/<slug>/p3fixt/` into `uploads/<resolved id>/p3fixt/`,
and its docblock calls them "deliberately synthetic tiles, because a fixture must never be mistaken
for a real product photograph". Three stores' tiles were committed with NO generator, so the only
way to add a store's catalogue was to produce images by some unrecorded means. That is the same
shape as a measurement with no instrument: the artefact exists and nobody can re-derive it.

WHAT IT DOES NOT CLAIM. It does NOT reproduce the three committed sets byte for byte, and measured,
it could not: `p3fixt-homs-tech` and `p3fixt-latakia-green` are flat two-colour tiles in this idiom
(an 18px-inset rounded outline and a centred bold label), but `aleppo-soap`'s are NOISY -- its most
common pixel covers 32,400 of 360,000 against 341,042 for the other two -- so at least two different
producers made the committed tree. This generator writes the flat idiom only, and says so here
rather than letting a reader infer that running it would rewrite what is already committed.

IT WRITES ONLY INSIDE THE STORE DIRECTORY IT IS GIVEN, and refuses a slug that is not in SPECS, so
it cannot overwrite another store's committed tiles by a typo in an argument.
"""
import argparse
import os
import sys

from PIL import Image, ImageDraw, ImageFont

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '..', '..'))
MEDIA = os.path.join(ROOT, 'docs', 'development', 'phase-3', 'fixtures', 'media', 'by-slug')
FONT = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'

SIZE = 600
INSET = 18          # measured off the committed tiles: first non-background pixel on row 300
RADIUS = 28

# slug -> (background, foreground, [(filename, label), ...])
SPECS = {
    'p3fixt-no-theme': (
        (54, 40, 21), (255, 205, 150),
        [
            ('cat-paper', 'Paper'), ('cat-ink', 'Ink'), ('cat-binding', 'Binding'),
            ('brand-palmyra', 'Palmyra'), ('brand-euphrates', 'Euphrates'),
            ('notebook-a5', 'A5 Notebook'), ('notebook-pocket', 'Pocket Notebook'),
            ('journal-linen', 'Linen Journal'), ('ink-walnut', 'Walnut Ink'),
            ('ink-indigo', 'Indigo Ink'), ('pen-reed', 'Reed Pen'),
            ('folder-card', 'Card Folder'), ('binder-cloth', 'Cloth Binder'),
        ],
    ),
}


def wrap(draw, text, font, max_width):
    """Greedy word wrap. A single word wider than the box is left on its own line rather than cut."""
    lines, current = [], ''
    for word in text.split():
        trial = (current + ' ' + word).strip()
        if draw.textlength(trial, font=font) <= max_width or not current:
            current = trial
        else:
            lines.append(current)
            current = word
    if current:
        lines.append(current)
    return lines


def tile(path, label, bg, fg):
    img = Image.new('RGB', (SIZE, SIZE), bg)
    d = ImageDraw.Draw(img)
    d.rounded_rectangle([INSET, INSET, SIZE - 1 - INSET, SIZE - 1 - INSET],
                        radius=RADIUS, outline=fg, width=2)

    box = SIZE - 2 * (INSET + 40)
    # Shrink until the wrapped label fits the box in BOTH directions. A fixed size would
    # overflow 'Pocket Notebook' and underfill 'Ink'.
    for pts in range(92, 23, -4):
        font = ImageFont.truetype(FONT, pts)
        lines = wrap(d, label, font, box)
        line_h = int(pts * 1.18)
        if len(lines) * line_h <= box and max(d.textlength(l, font=font) for l in lines) <= box:
            break

    total = len(lines) * line_h
    y = (SIZE - total) // 2
    for line in lines:
        d.text((SIZE // 2, y + line_h // 2), line, font=font, fill=fg, anchor='mm')
        y += line_h

    img.save(path, 'PNG')


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--store', required=True, help='a slug present in SPECS')
    args = ap.parse_args()

    if args.store not in SPECS:
        sys.stderr.write('REFUSING: %s is not in SPECS. Known: %s\n'
                         % (args.store, ', '.join(sorted(SPECS))))
        return 2

    bg, fg, items = SPECS[args.store]
    out = os.path.join(MEDIA, args.store, 'p3fixt')
    os.makedirs(out, exist_ok=True)

    for name, label in items:
        tile(os.path.join(out, name + '.png'), label, bg, fg)
        print('  wrote %s.png  "%s"' % (name, label))

    print('%d tile(s) in %s' % (len(items), out))
    return 0


if __name__ == '__main__':
    sys.exit(main())
