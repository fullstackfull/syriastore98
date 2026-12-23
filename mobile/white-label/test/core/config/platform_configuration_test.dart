import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/white_label.dart';

void main() {
  const good = PlatformConfiguration(
    androidApplicationId: 'com.acme.shop',
    iosBundleId: 'com.acme.shop',
    firebaseProjectId: 'acme-shop-1a2b3',
    deepLinkHost: 'shop.acme.com',
    urlScheme: 'acmeshop',
  );

  test('a well-formed configuration has no issues', () {
    expect(good.validate(), isEmpty);
  });

  group('a URL scheme the app may not claim', () {
    PlatformConfiguration withScheme(String scheme) => PlatformConfiguration(
          androidApplicationId: 'com.acme.shop',
          iosBundleId: 'com.acme.shop',
          firebaseProjectId: 'acme-shop-1a2b3',
          deepLinkHost: 'shop.acme.com',
          urlScheme: scheme,
        );

    for (final scheme in [
      'http',
      'https',
      'file',
      'content',
      'tel',
      'mailto',
      'sms',
      'geo',
      'market',
      'intent',
      'javascript',
      'data',
      'ftp',
      'about',
      'fb123456789012345',
      'com.googleusercontent.apps.123456-abcdef',
    ]) {
      test('"$scheme" is refused', () {
        expect(withScheme(scheme).validate().errors.map((i) => i.code),
            contains('url_scheme_reserved'));
      });
    }

    test('an ordinary custom scheme and look-alikes are fine', () {
      for (final scheme in ['acmeshop', 'httpsx', 'myhttp', 'fbshop', 'fb']) {
        expect(withScheme(scheme).validate(), isEmpty, reason: scheme);
      }
    });
  });

  test('template placeholders are errors, not warnings', () {
    const withPlaceholder = PlatformConfiguration(
      androidApplicationId: 'com.acme.shop',
      iosBundleId: 'com.acme.shop',
      firebaseProjectId: 'acme-shop',
      deepLinkHost: 'YOUR_DOMAIN_HERE',
      urlScheme: 'acmeshop',
    );
    expect(withPlaceholder.validate().errors.map((i) => i.code),
        contains('deep_link_host_placeholder'));
  });

  test('punycode (IDN) top-level domains are valid deep-link hosts', () {
    const idn = PlatformConfiguration(
      androidApplicationId: 'com.acme.shop',
      iosBundleId: 'com.acme.shop',
      firebaseProjectId: 'acme-shop',
      deepLinkHost: 'shop.xn--ogbpf8fl',
      urlScheme: 'acmeshop',
    );
    expect(idn.validate(), isEmpty);
  });

  test('the com.example placeholder is matched by segment, not substring', () {
    PlatformConfiguration withId(String id) => PlatformConfiguration(
          androidApplicationId: id,
          iosBundleId: id,
          firebaseProjectId: 'acme-shop',
          deepLinkHost: '',
          urlScheme: '',
        );
    for (final placeholder in ['com.example', 'com.example.app']) {
      expect(withId(placeholder).validate().errors.map((i) => i.code),
          contains('android_application_id_placeholder'),
          reason: placeholder);
    }
    for (final real in ['com.examplepharma.app', 'com.examples.shop']) {
      expect(withId(real).validate().errors, isEmpty, reason: real);
    }
  });

  test('an Android applicationId needs at least two segments', () {
    const bad = PlatformConfiguration(
      androidApplicationId: 'shop',
      iosBundleId: 'com.acme.shop',
      firebaseProjectId: 'acme-shop',
      deepLinkHost: '',
      urlScheme: '',
    );
    expect(bad.validate().errors.map((i) => i.code),
        contains('android_application_id_invalid'));
  });

  test('a missing deep-link host is allowed (no web shop yet)', () {
    const none = PlatformConfiguration(
      androidApplicationId: 'com.acme.shop',
      iosBundleId: 'com.acme.shop',
      firebaseProjectId: 'acme-shop',
      deepLinkHost: '',
      urlScheme: '',
    );
    expect(none.validate().hasErrors, isFalse);
  });

  test('differing Android and iOS ids are only a warning', () {
    const differ = PlatformConfiguration(
      androidApplicationId: 'com.acme.shop',
      iosBundleId: 'com.acme.shop.ios',
      firebaseProjectId: 'acme-shop',
      deepLinkHost: '',
      urlScheme: '',
    );
    final issues = differ.validate();
    expect(issues.hasErrors, isFalse);
    expect(issues.warnings.map((i) => i.code), contains('platform_ids_differ'));
  });

  test('the template identity is a warning in development, an error in release',
      () {
    final template = AppBuildConfig.current.platform;
    final dev = template.validate();
    expect(dev.hasErrors, isFalse, reason: dev.join('\n'));
    expect(dev.warnings.map((i) => i.code),
        containsAll(['template_identity', 'firebase_project_id_missing']));

    final release = template.validate(production: true);
    final codes = release.errors.map((i) => i.code).toList();
    expect(codes, contains('template_identity_in_release'));
    expect(codes, contains('firebase_project_id_missing'));
  });

  test('an ordinary placeholder is an error in every mode', () {
    const placeholder = PlatformConfiguration(
      androidApplicationId: 'com.acme.shop',
      iosBundleId: 'com.acme.shop',
      firebaseProjectId: 'acme-shop',
      deepLinkHost: 'YOUR_DOMAIN_HERE',
      urlScheme: '',
    );
    for (final production in [false, true]) {
      expect(
          placeholder
              .validate(production: production)
              .errors
              .map((i) => i.code),
          contains('deep_link_host_placeholder'));
    }
  });
}
