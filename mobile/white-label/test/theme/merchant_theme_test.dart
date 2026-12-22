import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/merchant_palette.dart';
import 'package:syriapharmacy/core/config/merchant_runtime_config.dart';
import 'package:syriapharmacy/theme/custom_theme_colors.dart';
import 'package:syriapharmacy/theme/dark_theme.dart';
import 'package:syriapharmacy/theme/functional_colors.dart';
import 'package:syriapharmacy/theme/light_theme.dart';

/// Two synthetic merchants with visibly different styles must get two
/// different applications out of the one template (P3-2), and nothing of the
/// first may survive into the second.
void main() {
  /// Acme Shop: teal. Zephyr Mart: warm orange. Both fictional.
  MerchantPalette acme() =>
      MerchantPalette.fromBranding(BrandingTokens.fromJson(const {
        'primary_color': '#00897B',
        'secondary_color': '#1565C0',
      }));
  MerchantPalette zephyr() =>
      MerchantPalette.fromBranding(BrandingTokens.fromJson(const {
        'primary_color': '#E2601A',
      }));

  setUp(BrandColors.resetToTemplate);
  tearDown(BrandColors.resetToTemplate);

  group('the palette in force', () {
    test('a build without a merchant draws the template palette', () {
      expect(BrandColors.palette, MerchantPalette.template);
      expect(BrandColors.primary, MerchantPalette.template.primary);
      expect(light().colorScheme.primary, MerchantPalette.template.primary);
    });

    test('apply installs a merchant palette; nothing of it leaks afterwards',
        () {
      BrandColors.apply(acme());
      expect(BrandColors.primary, const Color(0xFF00897B));
      expect(BrandColors.blue, const Color(0xFF1565C0));
      final acmeInk = BrandColors.ink;

      BrandColors.apply(zephyr());
      expect(BrandColors.primary, const Color(0xFFE2601A));
      expect(BrandColors.blue, isNot(const Color(0xFF1565C0)),
          reason: "merchant A's secondary is gone");
      expect(BrandColors.ink, isNot(acmeInk));
      expect(BrandGradients.primary.colors,
          [BrandColors.primary, BrandColors.palette.gradientFar]);

      BrandColors.resetToTemplate();
      expect(BrandColors.palette, MerchantPalette.template);
    });

    test('the gradients follow the palette, not a compiled brand', () {
      BrandColors.apply(acme());
      expect(BrandGradients.primary.colors.first, const Color(0xFF00897B));
      expect(BrandGradients.flash.colors.first, BrandColors.blue);
      expect(BrandGradients.primary.colors.first, BrandColors.primary);
      expect(BrandGradients.campaign.colors.length, 3);
    });
  });

  group('ThemeData of a merchant', () {
    test('merchant A receives only A, merchant B only B', () {
      BrandColors.apply(acme());
      final lightA = light();
      final darkA = dark();
      BrandColors.apply(zephyr());
      final lightB = light();
      final darkB = dark();

      expect(lightA.colorScheme.primary, const Color(0xFF00897B));
      expect(lightB.colorScheme.primary, const Color(0xFFE2601A));
      for (final pair in <List<ThemeData>>[
        [lightA, lightB],
        [darkA, darkB]
      ]) {
        final a = pair[0], b = pair[1];
        expect(a.primaryColor, isNot(b.primaryColor));
        expect(a.colorScheme.primary, isNot(b.colorScheme.primary));
        expect(a.colorScheme.secondary, isNot(b.colorScheme.secondary));
        expect(a.colorScheme.onSecondary, isNot(b.colorScheme.onSecondary));
        expect(a.hintColor, isNot(b.hintColor));
        expect(
            a.textTheme.bodyLarge!.color, isNot(b.textTheme.bodyLarge!.color));
      }
      expect(
          darkA.scaffoldBackgroundColor, isNot(darkB.scaffoldBackgroundColor),
          reason: 'the night surfaces carry the merchant hue too');
      expect(darkA.cardColor, isNot(darkB.cardColor));
    });

    test('state colours are the same for both merchants', () {
      BrandColors.apply(acme());
      final a = light();
      BrandColors.apply(zephyr());
      final b = light();
      for (final theme in <ThemeData>[a, b]) {
        expect(theme.colorScheme.error, FunctionalColors.danger);
        expect(theme.colorScheme.onTertiaryContainer, FunctionalColors.success);
        expect(theme.colorScheme.shadow, FunctionalColors.shadow);
      }
      expect(dark().colorScheme.error, FunctionalColors.danger);
    });

    test('the dark theme keeps its text readable for either merchant', () {
      for (final palette in <MerchantPalette>[acme(), zephyr()]) {
        BrandColors.apply(palette);
        final theme = dark();
        final body = theme.textTheme.bodyLarge!.color!;
        for (final surface in <Color>[
          theme.scaffoldBackgroundColor,
          theme.cardColor,
          theme.colorScheme.surface,
        ]) {
          expect(MerchantPalette.contrastRatio(body, surface),
              greaterThanOrEqualTo(7.0),
              reason: '$palette on $surface');
        }
      }
    });
  });

  group('colours published at runtime by the shop configuration', () {
    // Before P3-2 both arguments were accepted and ignored, so a shop that
    // published a colour pair never saw it.
    test('a published pair reaches the theme and the derived colours', () {
      BrandColors.apply(acme());
      const published = Color(0xFF6A1B9A);
      final theme = light(primaryColor: published);
      expect(theme.colorScheme.primary, published);
      expect(theme.primaryColor, published);
      expect(theme.textTheme.bodyMedium!.color, published);
      expect(theme.hintColor, isNot(BrandColors.mutedText),
          reason: 'the supporting colours follow the published colour');
      expect(dark(primaryColor: published).colorScheme.primary, published);
    });

    test('a published secondary alone keeps the merchant primary', () {
      BrandColors.apply(acme());
      final theme = light(secondaryColor: const Color(0xFFAD1457));
      expect(theme.colorScheme.primary, const Color(0xFF00897B));
      expect(theme.colorScheme.secondary, const Color(0xFFAD1457));
    });

    test('no published colour means the merchant palette, unchanged', () {
      BrandColors.apply(acme());
      expect(themePalette(null, null), BrandColors.palette);
      expect(light().colorScheme.secondary, const Color(0xFF1565C0));
    });
  });

  // The tri-state mode and its migration are tested in
  // test/theme/theme_mode_test.dart (BR-4).
}
