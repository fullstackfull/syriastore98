import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/white_label.dart';

void main() {
  test(
      'by default every feature is enabled — nothing is switched off in Phase 1',
      () {
    const caps = FeatureCapabilities.all();
    for (final feature in AppFeature.values) {
      expect(caps.isEnabled(feature), isTrue, reason: feature.key);
    }
    expect(caps.source, CapabilitySource.buildDefault);
  });

  test('wire keys are snake_case and round-trip', () {
    expect(AppFeature.loyaltyPoints.key, 'loyalty_points');
    expect(AppFeature.socialLoginApple.key, 'social_login_apple');
    for (final feature in AppFeature.values) {
      expect(AppFeature.fromKey(feature.key), feature);
      expect(AppFeature.fromKey(feature.name), feature);
    }
    expect(AppFeature.fromKey('loyalty-points'), AppFeature.loyaltyPoints);
    expect(AppFeature.fromKey('does_not_exist'), isNull);
  });

  test('a merchant map only disables what it explicitly turns off', () {
    final caps = FeatureCapabilities.fromMap({
      'wallet': false,
      'chat': 0,
      'referral': 'off',
      'loyalty_points': true,
      'brand_new_thing': false,
      'refunds': null,
    });
    expect(caps.isDisabled(AppFeature.wallet), isTrue);
    expect(caps.isDisabled(AppFeature.chat), isTrue);
    expect(caps.isDisabled(AppFeature.referral), isTrue);
    expect(caps.isEnabled(AppFeature.loyaltyPoints), isTrue);
    expect(caps.isEnabled(AppFeature.refunds), isTrue);
    expect(caps.isEnabled(AppFeature.cart), isTrue);
    expect(caps.unknownKeys, ['brand_new_thing']);
    expect(caps.source, CapabilitySource.merchantConfig);
  });

  test('copyWith is immutable', () {
    const base = FeatureCapabilities.all();
    final next = base.copyWith(disable: [AppFeature.blog]);
    expect(base.isEnabled(AppFeature.blog), isTrue);
    expect(next.isEnabled(AppFeature.blog), isFalse);
    expect(next.copyWith(enable: [AppFeature.blog]).isEnabled(AppFeature.blog),
        isTrue);
  });

  test('a retired key is recorded, not reported as unknown (D-044)', () {
    // A document from before a retirement reaches a build that no longer has
    // the feature. Two things must not happen: it must not be read as "this
    // app is older than the server" (which sends someone looking for a
    // feature to implement), and a `true` in it must not turn anything on.
    final caps = FeatureCapabilities.fromMap(const <String, Object?>{
      'health_tools': true,
      'HEALTH-TOOLS': false,
      'brand_new_thing': false,
      'wallet': false,
    });
    expect(caps.retiredKeys, ['health_tools', 'health_tools'],
        reason: 'both spellings normalise to the one retired key');
    expect(caps.unknownKeys, ['brand_new_thing']);
    expect(caps.isDisabled(AppFeature.wallet), isTrue);
    expect(caps.enabled.length, AppFeature.values.length - 1,
        reason: 'the retired key enabled and disabled nothing');
    expect(caps.copyWith(disable: [AppFeature.blog]).retiredKeys,
        ['health_tools', 'health_tools'],
        reason: 'copyWith carries the diagnosis');
  });

  test('every retired key is really gone from the register', () {
    // The register and the retired list are the same decision seen twice; a
    // key in both would mean a feature was "retired" and still shipped.
    for (final key in retiredFeatureKeys.keys) {
      expect(AppFeature.fromKey(key), isNull, reason: key);
      expect(const FeatureCapabilities.all().toJson().containsKey(key), isFalse,
          reason: key);
    }
  });

  test('toJson lists every feature exactly once', () {
    final json = const FeatureCapabilities.all().toJson();
    expect(json.length, AppFeature.values.length);
    expect(json.values.every((v) => v), isTrue);
  });
}
