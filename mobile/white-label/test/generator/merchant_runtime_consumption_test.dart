import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/config/merchant_palette.dart';
import 'package:syriapharmacy/core/config/merchant_presentation.dart';
import 'package:syriapharmacy/core/config/merchant_runtime_config.dart';

import '../../tool/merchant_generator/build_plan.dart';
import '../../tool/merchant_generator/manifest.dart';
import 'synthetic_merchants.dart';

/// The whole chain, end to end: what the platform writes into a merchant's
/// manifest must be what that merchant's app shows (P3-1, P3-2).
///
/// manifest -> generator -> embedded runtime document -> MerchantRuntimeConfig
/// -> MerchantPalette / MerchantPresentation. The two synthetic merchants
/// differ visibly, so the test can show that nothing of one reaches the other.
void main() {
  final build = AppBuildConfig.current;

  MerchantRuntimeConfig configOf(SyntheticMerchant merchant) {
    final parsed = parseMerchantManifest(merchant.manifestCopy());
    expect(parsed.manifest, isNotNull, reason: '${parsed.issues}');
    final plan = planMerchantBuild(parsed.manifest!, merchant.bundleCopy());
    expect(
        plan.issues.where((i) => i.severity == ConfigSeverity.error), isEmpty);
    return MerchantRuntimeConfig.fromJson(plan.runtimeDocument,
        source: MerchantConfigOrigin.bundled);
  }

  late MerchantRuntimeConfig acme;
  late MerchantRuntimeConfig bravo;

  setUpAll(() {
    acme = configOf(acmeMerchant());
    bravo = configOf(bravoMerchant());
  });

  group('the palette each merchant ends up with', () {
    test('is the one its manifest asked for', () {
      expect(MerchantPalette.fromBranding(acme.branding).primary,
          acme.branding.primaryColor);
      expect(MerchantPalette.fromBranding(bravo.branding).primary,
          bravo.branding.primaryColor);
      expect(acme.branding.primaryColor, isNot(bravo.branding.primaryColor),
          reason: 'the two synthetic merchants must differ visibly');
    });

    test('shares no identity colour with the other merchant', () {
      final a = MerchantPalette.fromBranding(acme.branding).describe();
      final b = MerchantPalette.fromBranding(bravo.branding).describe();
      final shared = a.keys.where((k) => a[k] == b[k]).toSet();
      // Only the functional roles may agree (label colours, rating stars).
      expect(
          shared.difference(const <String>{
            'onPrimary',
            'onSecondary',
            'onAccent',
            'onDark',
            'star',
          }),
          isEmpty,
          reason: 'leaked: $shared');
    });

    test('is the same on every run (the document is the only input)', () {
      expect(MerchantPalette.fromBranding(acme.branding),
          MerchantPalette.fromBranding(configOf(acmeMerchant()).branding));
    });

    test('is readable: the solved text colours hold for both merchants', () {
      for (final config in <MerchantRuntimeConfig>[acme, bravo]) {
        final p = MerchantPalette.fromBranding(config.branding);
        expect(MerchantPalette.contrastRatio(p.ink, p.surface),
            greaterThanOrEqualTo(7.0));
        expect(MerchantPalette.contrastRatio(p.onDark, p.darkBackground),
            greaterThanOrEqualTo(7.0));
        expect(MerchantPalette.contrastRatio(p.onPrimary, p.primary),
            greaterThanOrEqualTo(4.5));
      }
    });
  });

  group('what each merchant\'s app shows', () {
    test('its own name, languages, currency and contact channels', () {
      final a = MerchantPresentation(config: acme, build: build);
      final b = MerchantPresentation(config: bravo, build: build);

      expect(a.name, isNot(b.name));
      expect(a.name, isNot(build.appName), reason: 'not the template name');
      expect(b.name, isNot(build.appName));

      for (final presentation in <MerchantPresentation>[a, b]) {
        expect(presentation.languages, isNotEmpty);
        expect(presentation.languages.every((l) => l.imageUrl != null), isTrue);
        expect(
            presentation.defaultLanguageCode,
            presentation.languages
                    .map((l) => l.languageCode)
                    .contains(presentation.defaultLanguageCode)
                ? presentation.defaultLanguageCode
                : presentation.languages.first.languageCode);
      }

      // Nothing of A is in B.
      final aValues = <String>{
        a.name,
        ...a.contacts.map((c) => c.value),
        ...a.socialLinks.map((s) => s.url.toString()),
        ...a.languages.map((l) => l.languageName ?? ''),
      }..removeWhere((v) => v.isEmpty);
      final bValues = <String>{
        b.name,
        ...b.contacts.map((c) => c.value),
        ...b.socialLinks.map((s) => s.url.toString()),
      }..removeWhere((v) => v.isEmpty);
      for (final value in bValues) {
        expect(aValues, isNot(contains(value)), reason: value);
      }
    });

    test('a feature a merchant switched off stays off in its app only', () {
      final a = MerchantPresentation(config: acme, build: build);
      final b = MerchantPresentation(config: bravo, build: build);
      // Whatever the synthetic manifests disable, each app must mirror its own
      // document and not the other's.
      expect(a.config.features.disabled, acme.features.disabled);
      expect(b.config.features.disabled, bravo.features.disabled);
      for (final feature in acme.features.disabled) {
        expect(a.isEnabled(feature), isFalse, reason: feature.name);
      }
      for (final feature in bravo.features.disabled) {
        expect(b.isEnabled(feature), isFalse, reason: feature.name);
      }
    });
  });

  test('a build with no merchant document stays on the template', () {
    final template = MerchantPresentation(
        config: MerchantRuntimeConfig.fallback(build), build: build);
    expect(template.name, build.appName);
    expect(MerchantPalette.fromBranding(template.config.branding),
        MerchantPalette.template);
  });
}
