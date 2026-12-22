import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/merchant_palette.dart';
import 'package:syriapharmacy/core/config/launch_colors.dart';
import 'package:syriapharmacy/core/config/merchant_runtime_config.dart';

/// `MerchantPalette` turns one merchant's two branding colours into the whole
/// chrome palette the app draws with (P3-2). It is a pure function of its
/// inputs: the same manifest gives the same colours in every build, and no
/// colour of a previous merchant can enter, because nothing but the inputs and
/// the template's own launch colour is read.
void main() {
  // Two synthetic merchants with visibly different styles (fictional).
  const acmeTeal = Color(0xFF00897B); // Acme Shop: teal
  const zephyrOrange = Color(0xFFE2601A); // Zephyr Mart: warm orange

  double contrast(Color a, Color b) => MerchantPalette.contrastRatio(a, b);

  group('derivation', () {
    test('the same primary always gives the same palette', () {
      final a = MerchantPalette.fromColors(primary: acmeTeal);
      final b = MerchantPalette.fromColors(primary: acmeTeal);
      expect(a, b);
      expect(a.hashCode, b.hashCode);
      expect(a.describe(), b.describe());
    });

    test('the primary is kept exactly as the merchant gave it', () {
      expect(MerchantPalette.fromColors(primary: acmeTeal).primary, acmeTeal);
      expect(MerchantPalette.fromColors(primary: zephyrOrange).primary,
          zephyrOrange);
    });

    test('a given secondary is kept; otherwise it is derived from the primary',
        () {
      const given = Color(0xFF1565C0);
      expect(
          MerchantPalette.fromColors(primary: acmeTeal, secondary: given)
              .secondary,
          given);
      final derived = MerchantPalette.fromColors(primary: acmeTeal).secondary;
      expect(derived, isNot(acmeTeal));
      expect(HSLColor.fromColor(derived).saturation, greaterThan(0.15),
          reason: 'a coloured primary gives a coloured secondary');
    });

    test('a grey primary gives a grey palette: no hue is invented', () {
      const grey = Color(0xFF4A4A4A);
      final palette = MerchantPalette.fromColors(primary: grey);
      for (final colour in <Color>[
        palette.secondary,
        palette.accent,
        palette.ink,
        palette.surface,
        palette.mutedText,
      ]) {
        expect(HSLColor.fromColor(colour).saturation, lessThan(0.10),
            reason: '$colour');
      }
    });

    test('two merchants share no colour of the palette', () {
      final a = MerchantPalette.fromColors(primary: acmeTeal);
      final b = MerchantPalette.fromColors(primary: zephyrOrange);
      final shared = <String>[];
      a.describe().forEach((key, value) {
        if (b.describe()[key] == value) shared.add(key);
      });
      // The functional roles may agree: a label colour is black or white, and
      // the rating stars are the same amber in every shop. Every colour that
      // carries identity must differ.
      expect(
          shared.toSet().difference(const <String>{
            'onPrimary',
            'onSecondary',
            'onAccent',
            'onDark',
            'star',
          }),
          isEmpty,
          reason: 'identity colours leaked between two merchants: $shared');
    });
  });

  group('readability (WCAG 2.1)', () {
    for (final primary in <Color>[
      acmeTeal,
      zephyrOrange,
      const Color(0xFF1A237E), // the template default: very dark
      const Color(0xFFFFEB3B), // a very light brand
      const Color(0xFF000000),
      const Color(0xFFFFFFFF),
      const Color(0xFF7F7F7F),
    ]) {
      test('body and muted text stay readable on $primary surfaces', () {
        final p = MerchantPalette.fromColors(primary: primary);
        expect(contrast(p.ink, p.surface), greaterThanOrEqualTo(7.0),
            reason: 'ink on surface (AAA body text)');
        expect(contrast(p.ink, p.surfaceDeep), greaterThanOrEqualTo(7.0),
            reason: 'ink on the deeper surface');
        expect(contrast(p.inkSoft, p.surface), greaterThanOrEqualTo(4.5),
            reason: 'secondary text');
        expect(contrast(p.mutedText, p.surface), greaterThanOrEqualTo(4.5),
            reason: 'hint and helper text');
        expect(contrast(p.onPrimary, p.primary), greaterThanOrEqualTo(4.5),
            reason: 'a label on a primary button');
        expect(contrast(p.onSecondary, p.secondary), greaterThanOrEqualTo(4.5),
            reason: 'a label on a secondary button');
        expect(contrast(p.onAccent, p.accent), greaterThanOrEqualTo(4.5),
            reason: 'a label on an accent chip');
        for (final night in <Color>[
          p.darkBackground,
          p.darkSurface,
          p.darkElevated
        ]) {
          expect(contrast(p.onDark, night), greaterThanOrEqualTo(7.0),
              reason: 'dark-theme body text on $night');
          expect(contrast(p.darkMuted, night), greaterThanOrEqualTo(4.5),
              reason: 'dark-theme hint text on $night');
        }
        expect(HSLColor.fromColor(p.darkBackground).lightness, lessThan(0.2),
            reason: 'the dark scaffold is dark');
      });
    }

    test('the primary gradient keeps its label readable at both ends', () {
      for (final primary in <Color>[acmeTeal, zephyrOrange]) {
        final p = MerchantPalette.fromColors(primary: primary);
        for (final stop in p.primaryGradient.colors) {
          expect(contrast(p.onPrimary, stop), greaterThanOrEqualTo(3.0),
              reason: '$primary: $stop');
        }
      }
    });
  });

  group('gradients', () {
    test('every gradient is built from the palette, never from a literal', () {
      final p = MerchantPalette.fromColors(primary: acmeTeal);
      expect(p.primaryGradient.colors, [p.primary, p.gradientFar]);
      expect(p.flashGradient.colors, [p.secondary, p.accent]);
      expect(p.campaignGradient.colors.length, 3);
      for (final colour in p.campaignGradient.colors) {
        expect(HSLColor.fromColor(colour).lightness, lessThan(0.5),
            reason: 'the campaign cover is dark: $colour');
      }
      expect(p.campaignGradient.colors.first, isNot(p.primary),
          reason: 'darkened, not the raw brand colour');
    });
  });

  group('the template default', () {
    test('it is the template launch colour, not a merchant colour', () {
      expect(MerchantPalette.template.primary, LaunchColors.templateBackground);
      expect(MerchantPalette.template,
          MerchantPalette.fromColors(primary: LaunchColors.templateBackground));
    });

    test('it carries none of the colours of the former brand', () {
      // The three accents that used to be compiled in (OI-057). The values are
      // written here only so a reintroduction fails this test.
      const retired = <int>[0xFF7B3FE4, 0xFF26ABF2, 0xFFBF23CD];
      final values = MerchantPalette.template
          .describe()
          .values
          .map((hex) => int.parse(hex, radix: 16))
          .toSet();
      for (final colour in retired) {
        expect(values, isNot(contains(colour)),
            reason: 'a retired brand colour is back in the template palette');
      }
    });
  });

  group('from the merchant runtime configuration', () {
    test('branding colours are used when the document has them', () {
      final branding = BrandingTokens.fromJson(const {
        'primary_color': '#00897B',
        'secondary_color': '#1565C0',
      });
      final palette = MerchantPalette.fromBranding(branding);
      expect(palette.primary, acmeTeal);
      expect(palette.secondary, const Color(0xFF1565C0));
    });

    test('an absent or unreadable branding block gives the template palette',
        () {
      expect(MerchantPalette.fromBranding(null), MerchantPalette.template);
      expect(MerchantPalette.fromBranding(BrandingTokens.fromJson(const {})),
          MerchantPalette.template);
      expect(
          MerchantPalette.fromBranding(
              BrandingTokens.fromJson(const {'primary_color': 'not a colour'})),
          MerchantPalette.template,
          reason: 'an invalid colour is reported by validate(), never guessed');
    });

    test('a secondary alone still gives that merchant its own palette', () {
      final palette = MerchantPalette.fromBranding(
          BrandingTokens.fromJson(const {'secondary_color': '#E2601A'}));
      expect(palette.secondary, zephyrOrange);
      expect(palette.primary, MerchantPalette.template.primary,
          reason: 'the primary falls back to the template, not to a merchant');
      expect(palette, isNot(MerchantPalette.template));
    });
  });
}
