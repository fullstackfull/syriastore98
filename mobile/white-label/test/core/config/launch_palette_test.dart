import 'package:flutter/painting.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/launch_colors.dart';
import 'package:syriapharmacy/core/config/launch_palette.dart';

/// Every colour of the launch overlay comes from the launch background
/// (LAUNCH_BACKGROUND) through one pure function, so no merchant's (or the
/// previous brand's) colour lives in the reusable code and a light or dark
/// merchant colour keeps its wordmark readable.
const _white = Color(0xFFFFFFFF);

/// Fictional merchant colours (a deep green, a cream, a signal yellow...).
const _dark = Color(0xFF0B3D2E);
const _light = Color(0xFFF4EFE6);
const _yellow = Color(0xFFFFD60A);
const _template = Color(0xFF1A237E);
const _black = Color(0xFF000000);

/// A coarse RGB cube plus the whole grey ramp: the colours a merchant might pick.
final List<Color> _sweep = <Color>[
  for (var r = 0; r <= 255; r += 51)
    for (var g = 0; g <= 255; g += 51)
      for (var b = 0; b <= 255; b += 51) Color.fromARGB(255, r, g, b),
  for (var v = 0; v <= 255; v += 1) Color.fromARGB(255, v, v, v),
  _template,
  _yellow,
  _light,
  _dark,
];

double _contrast(Color a, Color b) => LaunchPalette.contrastRatio(a, b);

List<Color> _backdrops(LaunchPalette p) => <Color>[p.background, ...p.cover];

void main() {
  group('LaunchPalette.fromBackground', () {
    test('is deterministic: the same colour, the same palette', () {
      for (final c in <Color>[_template, _dark, _light, _yellow, _white]) {
        final a = LaunchPalette.fromBackground(c);
        final b = LaunchPalette.fromBackground(c);
        expect(a, b, reason: '$c');
        expect(a.hashCode, b.hashCode);
      }
    });

    test('the documented minimum is 3:1', () {
      expect(LaunchPalette.minimumContrast, 3.0);
    });

    test('different backgrounds give different palettes', () {
      expect(LaunchPalette.fromBackground(_dark),
          isNot(LaunchPalette.fromBackground(_template)));
    });

    test('the flat layer is the background, opaque', () {
      expect(LaunchPalette.fromBackground(_dark).background, _dark);
      // An alpha channel is ignored: the launch surface is never see-through.
      expect(LaunchPalette.fromBackground(const Color(0x800B3D2E)).background,
          _dark);
    });

    test('every stop is opaque or a stated alpha, and the shapes are fixed',
        () {
      final p = LaunchPalette.fromBackground(_dark);
      expect(p.cover, hasLength(3));
      expect(p.header, hasLength(2));
      expect(p.strip, hasLength(2));
      expect(p.glow, hasLength(2));
      for (final c in <Color>[...p.cover, ...p.header, ...p.strip]) {
        expect(c.a, 1.0);
      }
      expect(p.glow.first.a, closeTo(0.30, 0.01));
      expect(p.glow.last.a, 0.0);
      // The glow fades out in its own colour (no grey fringe).
      expect(p.glow.first.withValues(alpha: 0), p.glow.last);
    });
  });

  group('the default (#1A237E)', () {
    final p = LaunchPalette.fromBackground(_template);

    test('white on a dark colour', () {
      expect(p.foreground, _white);
      expect(p.background, _template);
      expect(LaunchColors.palette, p,
          reason: 'the build palette is the function applied to the build '
              'colour (the default here)');
    });

    test('the cover is the lerp toward white, pinned', () {
      expect(p.cover.map((c) => c.toARGB32()).toList(),
          <int>[0xFF484F98, 0xFF2C3588, 0xFF1A237E]);
      expect(p.cover, LaunchColors.coverFor(_template));
    });

    test('the derived colours are pinned (a formula change is deliberate)', () {
      expect(p.header.map((c) => c.toARGB32()).toList(), _pinnedHeader);
      expect(p.strip.map((c) => c.toARGB32()).toList(), _pinnedStrip);
      expect(p.accent.toARGB32(), _pinnedAccent);
      expect(p.hairlineTrack, _white.withValues(alpha: 0.12));
    });
  });

  group('readable foreground', () {
    test('a dark background gets a white foreground', () {
      final p = LaunchPalette.fromBackground(_dark);
      expect(p.foreground, _white);
      expect(_contrast(p.foreground, p.background), greaterThanOrEqualTo(4.5));
    });

    test('a light background gets a dark foreground (white-on-white is out)',
        () {
      for (final c in <Color>[_light, _white, const Color(0xFFFAFAFA)]) {
        final p = LaunchPalette.fromBackground(c);
        expect(p.foreground.computeLuminance(), lessThan(0.05), reason: '$c');
        expect(_contrast(p.foreground, p.background), greaterThanOrEqualTo(4.5),
            reason: '$c');
      }
    });

    test('pure white and pure black are the extremes', () {
      expect(_contrast(LaunchPalette.fromBackground(_white).foreground, _white),
          closeTo(21.0, 0.001));
      final black = LaunchPalette.fromBackground(const Color(0xFF000000));
      expect(
          _contrast(black.foreground, black.background), closeTo(21.0, 0.001));
    });

    test('a bright colour such as yellow takes the dark foreground', () {
      final p = LaunchPalette.fromBackground(_yellow);
      expect(p.foreground.computeLuminance(), lessThan(0.05));
    });

    test('the foreground stays readable on the whole opening cover', () {
      // Every colour of a coarse RGB sweep plus the full grey ramp: the wordmark
      // must keep at least 3:1 (large bold text) against the flat layer AND every
      // stop of the cover gradient it is drawn over.
      var worst = double.infinity;
      for (final c in _sweep) {
        final p = LaunchPalette.fromBackground(c);
        for (final backdrop in _backdrops(p)) {
          final ratio = _contrast(p.foreground, backdrop);
          if (ratio < worst) worst = ratio;
          expect(ratio, greaterThanOrEqualTo(3.0),
              reason: 'foreground ${p.foreground} on $backdrop (from $c)');
        }
      }
      // Documented worst case of the sweep, so a regression is visible.
      expect(worst, greaterThanOrEqualTo(3.0));
    });

    test('white or black: whichever has the better worst case on the cover',
        () {
      // A foreground chosen on the flat layer alone can lose to the other
      // candidate once the lighter cover stops are counted (mid greys).
      double worstOn(Color fg, LaunchPalette p) => _backdrops(p)
          .map((b) => _contrast(fg, b))
          .reduce((a, b) => a < b ? a : b);
      for (final c in _sweep) {
        final p = LaunchPalette.fromBackground(c);
        final other = p.foreground == _white ? _black : _white;
        expect(p.foreground, anyOf(_white, _black), reason: '$c');
        expect(worstOn(p.foreground, p),
            greaterThanOrEqualTo(worstOn(other, p) - 1e-9),
            reason: '$c');
      }
    });

    test('the header, where the small mark lands, keeps the same contrast', () {
      for (final c in _sweep) {
        final p = LaunchPalette.fromBackground(c);
        for (final stop in p.header) {
          expect(_contrast(p.foreground, stop), greaterThanOrEqualTo(3.0),
              reason: 'foreground on header $stop (from $c)');
        }
      }
    });

    test('the accent (rule, glow, hairline) stands out from the background',
        () {
      for (final c in _sweep) {
        final p = LaunchPalette.fromBackground(c);
        expect(_contrast(p.accent, p.background), greaterThanOrEqualTo(3.0),
            reason: 'accent on $c');
        for (final stop in p.strip) {
          expect(_contrast(stop, p.background), greaterThanOrEqualTo(3.0),
              reason: 'strip $stop on $c');
        }
      }
    });
  });

  group('derived, not borrowed', () {
    test('the previous brand\'s colours do not appear for other inputs', () {
      // 0xFF7B3FE4 / 0xFF26ABF2 / 0xFFBF23CD were the literals of the former
      // overlay. A palette built from an unrelated colour must not contain them.
      const legacy = <int>{0xFF7B3FE4, 0xFF26ABF2, 0xFFBF23CD};
      for (final c in <Color>[_dark, _light, _yellow, _white]) {
        final p = LaunchPalette.fromBackground(c);
        final all = <Color>[
          ...p.cover,
          ...p.header,
          ...p.strip,
          p.accent,
          p.foreground,
        ];
        for (final colour in all) {
          expect(legacy, isNot(contains(colour.toARGB32())), reason: '$c');
        }
      }
    });

    test('the header and strip are hue-shifted, not the background itself', () {
      final p = LaunchPalette.fromBackground(_dark);
      expect(p.header, isNot(contains(p.background)));
      expect(p.header.first, isNot(p.header.last));
      expect(p.strip.first, isNot(p.strip.last));
    });

    test('a grey background gets grey accents (nothing invented)', () {
      final p = LaunchPalette.fromBackground(const Color(0xFF303030));
      for (final c in <Color>[...p.header, ...p.strip, p.accent]) {
        final spread = [c.r, c.g, c.b].reduce((a, b) => a > b ? a : b) -
            [c.r, c.g, c.b].reduce((a, b) => a < b ? a : b);
        expect(spread, lessThan(0.02), reason: '$c should be neutral');
      }
    });
  });

  group('LaunchColors.coverFor is pinned', () {
    test('exact stops for one base', () {
      expect(LaunchColors.coverFor(_dark).map((c) => c.toARGB32()).toList(),
          <int>[0xFF3C6458, 0xFF1F4D3F, 0xFF0B3D2E]);
    });

    test('a white base has a flat cover', () {
      expect(LaunchColors.coverFor(_white), <Color>[_white, _white, _white]);
    });
  });
}

// Recorded output of the formula for the default colour (#1A237E: a blue and a
// violet header, a violet-to-pink rule), checked by eye and against the
// contrast tests above. Changing the formula changes these on purpose.
const List<int> _pinnedHeader = <int>[0xFF247CB1, 0xFF6324B1];
const List<int> _pinnedStrip = <int>[0xFFA356DC, 0xFFDC568F];
const int _pinnedAccent = 0xFFA356DC;
