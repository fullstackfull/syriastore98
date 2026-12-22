import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/app_environment.dart';

void main() {
  group('AppEnvironment.parse', () {
    test('nothing defined means development, which is the legacy behaviour',
        () {
      expect(AppEnvironment.parse(null), AppEnvironment.development);
      expect(AppEnvironment.parse(''), AppEnvironment.development);
      expect(AppEnvironment.parse('dev'), AppEnvironment.development);
    });

    test('accepts the usual spellings, case-insensitively', () {
      expect(AppEnvironment.parse('Production'), AppEnvironment.production);
      expect(AppEnvironment.parse('prod'), AppEnvironment.production);
      expect(AppEnvironment.parse('release'), AppEnvironment.production);
      expect(AppEnvironment.parse(' staging '), AppEnvironment.staging);
      expect(AppEnvironment.parse('stage'), AppEnvironment.staging);
    });

    test('an unknown value fails closed to production', () {
      expect(AppEnvironment.parse('produciton'), AppEnvironment.production);
      expect(AppEnvironment.parse('qa'), AppEnvironment.production);
    });
  });

  group('a release binary is always production (OI-030)', () {
    test('whatever APP_ENV says, including nothing', () {
      for (final raw in [null, '', 'development', 'dev', 'staging', 'qa']) {
        final env = AppEnvironment.resolve(raw, releaseBinary: true);
        expect(env, AppEnvironment.production, reason: 'APP_ENV=$raw');
        expect(env.allowInsecureTls, isFalse, reason: 'APP_ENV=$raw');
      }
    });

    test(
        'outside a release binary the define is honoured (debug, profile, tests)',
        () {
      expect(AppEnvironment.resolve('development', releaseBinary: false),
          AppEnvironment.development);
      expect(AppEnvironment.resolve(null, releaseBinary: false),
          AppEnvironment.development);
      expect(AppEnvironment.resolve('staging', releaseBinary: false),
          AppEnvironment.staging);
      expect(AppEnvironment.resolve('qa', releaseBinary: false),
          AppEnvironment.production);
    });

    test('the override is reported so a pipeline can see it happened', () {
      expect(
          AppEnvironment.overriddenForRelease('development',
              releaseBinary: true),
          isTrue);
      expect(AppEnvironment.overriddenForRelease(null, releaseBinary: true),
          isTrue);
      expect(
          AppEnvironment.overriddenForRelease('production',
              releaseBinary: true),
          isFalse);
      expect(
          AppEnvironment.overriddenForRelease('development',
              releaseBinary: false),
          isFalse);
    });
  });

  test('the TLS bypass is never allowed in production', () {
    expect(AppEnvironment.production.allowInsecureTls, isFalse);
    expect(AppEnvironment.staging.allowInsecureTls, isTrue);
    expect(AppEnvironment.development.allowInsecureTls, isTrue);
  });

  test('a plain build (no --dart-define) is the development profile', () {
    // The test binary is compiled without APP_ENV, exactly like `flutter run`.
    expect(AppEnvironment.current, AppEnvironment.development);
    expect(AppEnvironment.rawDefine, 'development');
  });
}
