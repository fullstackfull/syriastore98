import 'dart:io';

import 'package:flutter/material.dart';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/merchant_runtime_config.dart';
import 'package:syriapharmacy/core/config/merchant_typography.dart';
import 'package:syriapharmacy/theme/dark_theme.dart';
import 'package:syriapharmacy/theme/light_theme.dart';

/// BR-11: a merchant selects among the type families the app carries. A font
/// is an asset, so a name the app does not carry cannot be drawn and must be
/// reported instead of silently showing the platform font.
/// The family a theme draws with: `ThemeData` keeps it in its text styles.
String? familyOf(ThemeData theme) =>
    theme.textTheme.bodyLarge?.fontFamily ??
    theme.primaryTextTheme.bodyLarge?.fontFamily;

void main() {
  setUp(MerchantTypography.resetToTemplate);
  tearDown(MerchantTypography.resetToTemplate);

  BrandingTokens branding(Object? family) => BrandingTokens.fromJson(
      <String, Object?>{if (family != null) 'font_family': family});

  test('the bundled families are exactly what pubspec.yaml declares', () {
    final declared = <String>{};
    for (final line in File('pubspec.yaml').readAsLinesSync()) {
      final match = RegExp(r'^\s*- family:\s*(\S+)\s*$').firstMatch(line);
      if (match != null) declared.add(match.group(1)!);
    }
    expect(declared, isNotEmpty, reason: 'the fonts section was not found');
    expect(MerchantTypography.bundledFamilies, declared,
        reason: 'a family the app does not carry cannot be selected, and one '
            'it carries should be selectable');
    expect(declared, contains(MerchantTypography.templateFamily));
  });

  test('the template family is in force until a merchant selects one', () {
    expect(MerchantTypography.family, MerchantTypography.templateFamily);
    expect(light().textTheme.bodyLarge, isNotNull);
    expect(familyOf(light()), MerchantTypography.templateFamily);
    expect(familyOf(dark()), MerchantTypography.templateFamily);
  });

  test('a selected bundled family reaches both themes', () {
    final other = MerchantTypography.bundledFamilies
        .firstWhere((f) => f != MerchantTypography.templateFamily);
    MerchantTypography.apply(other);
    expect(MerchantTypography.family, other);
    expect(familyOf(light()), other);
    expect(familyOf(dark()), other);
  });

  test('a family the app does not carry keeps the template family', () {
    for (final bad in <String?>[
      null,
      '',
      'Helvetica',
      'ibm_plex_sans_arabic', // case matters: the asset name is exact
      'Tajawal ',
    ]) {
      MerchantTypography.apply(bad);
      expect(MerchantTypography.family, MerchantTypography.templateFamily,
          reason: '$bad');
      expect(familyOf(light()), MerchantTypography.templateFamily);
    }
  });

  test('the document reports an unsupported family instead of hiding it', () {
    expect(branding('Tajawal').fontFamily, 'Tajawal');
    expect(
        MerchantRuntimeConfig.fromJson(const <String, Object?>{
          'schema_version': 1,
          'store': {'key': 's', 'display_name': 'Acme Shop'},
          'api': {'base_url': 'https://api.acme.example'},
          'branding': {'font_family': 'Helvetica'},
        }, source: MerchantConfigOrigin.bundled)
            .validate()
            .map((i) => i.code),
        contains('branding_font_unsupported'));
    expect(
        MerchantRuntimeConfig.fromJson(const <String, Object?>{
          'schema_version': 1,
          'store': {'key': 's', 'display_name': 'Acme Shop'},
          'api': {'base_url': 'https://api.acme.example'},
          'branding': {'font_family': 'Tajawal'},
        }, source: MerchantConfigOrigin.bundled)
            .validate()
            .map((i) => i.code),
        isNot(contains('branding_font_unsupported')));
  });

  test('familyFrom answers for a document, with or without a selection', () {
    expect(
        MerchantTypography.familyFrom(null), MerchantTypography.templateFamily);
    expect(MerchantTypography.familyFrom(branding(null)),
        MerchantTypography.templateFamily);
    expect(MerchantTypography.familyFrom(branding('Tajawal')), 'Tajawal');
    expect(MerchantTypography.familyFrom(branding('Helvetica')),
        MerchantTypography.templateFamily);
    expect(MerchantTypography.familyFrom(branding(42)),
        MerchantTypography.templateFamily,
        reason: 'a non-string is not a family');
  });

  test('no theme hard-codes a family any more', () {
    for (final path in const [
      'lib/theme/light_theme.dart',
      'lib/theme/dark_theme.dart'
    ]) {
      final source = File(path).readAsStringSync();
      expect(source, contains('fontFamily: MerchantTypography.family'),
          reason: path);
      for (final family in MerchantTypography.bundledFamilies) {
        expect(source, isNot(contains("'$family'")),
            reason: '$path still names $family');
      }
    }
  });

  test('two merchants do not leak a family into each other', () {
    MerchantTypography.apply('Tajawal');
    expect(familyOf(light()), 'Tajawal');
    MerchantTypography.apply(null);
    expect(familyOf(light()), MerchantTypography.templateFamily);
  });
}
