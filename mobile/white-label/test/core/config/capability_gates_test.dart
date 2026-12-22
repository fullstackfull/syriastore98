import 'package:flutter/foundation.dart' show TargetPlatform;
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/core/config/build_config_validator.dart';
import 'package:syriapharmacy/core/config/capability_gates.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';

const _googleId = '123456789-abc.apps.googleusercontent.com';

void main() {
  group('parseBoolDefine', () {
    test('true spellings, in any case and with spaces', () {
      for (final v in ['true', 'TRUE', ' True ', '1', 'yes', 'Yes', 'on']) {
        expect(parseBoolDefine(v), isTrue, reason: '"$v"');
      }
    });

    test('false spellings', () {
      for (final v in ['false', 'FALSE', ' False ', '0', 'no', 'off']) {
        expect(parseBoolDefine(v, defaultValue: true), isFalse, reason: '"$v"');
      }
    });

    test('empty, null or unrecognised values take the default (false)', () {
      for (final v in [null, '', '  ', 'ture', 'maybe', '2', 'enabled']) {
        expect(parseBoolDefine(v), isFalse, reason: '"$v"');
      }
      expect(parseBoolDefine('maybe', defaultValue: true), isTrue);
    });

    test('isRecognisedBoolDefine tells a typo from a real value', () {
      for (final v in [null, '', 'true', 'False', '1', 'off']) {
        expect(isRecognisedBoolDefine(v), isTrue, reason: '"$v"');
      }
      for (final v in ['ture', 'maybe', '2']) {
        expect(isRecognisedBoolDefine(v), isFalse, reason: '"$v"');
      }
    });
  });

  group('the build defines', () {
    test('all four default to off in the template build', () {
      expect(BuildDefines.appleSignInEnabled, 'false');
      expect(BuildDefines.attRequestEnabled, 'false');
      expect(BuildDefines.metaTrackingEnabled, 'false');
      expect(BuildDefines.metaAdvertiserIdEnabled, 'false');
      final current = AppBuildConfig.current;
      expect(current.appleSignInEnabled, isFalse);
      expect(current.attRequestEnabled, isFalse);
      expect(current.metaTrackingEnabled, isFalse);
      expect(current.metaAdvertiserIdEnabled, isFalse);
    });

    test('the compiled define reaches AppBuildConfig.current and the gates',
        () {
      // Whatever this test run was compiled with (the default is off; CI may
      // pass --dart-define=META_ADVERTISER_ID_ENABLED=true to exercise "on").
      final compiled = parseBoolDefine(BuildDefines.metaAdvertiserIdEnabled);
      expect(AppBuildConfig.current.metaAdvertiserIdEnabled, compiled);
      expect(CapabilityGates.fromBuild().collectsAdvertiserId, compiled);
    });

    test('they are known keys, so a release build does not reject them', () {
      expect(
          buildDefineKeys,
          containsAll(<String>[
            'APPLE_SIGN_IN_ENABLED',
            'ATT_REQUEST_ENABLED',
            'META_TRACKING_ENABLED',
            'META_ADVERTISER_ID_ENABLED',
          ]));
      final r = validateBuildDefines(<String, Object?>{
        'APPLE_SIGN_IN_ENABLED': true,
        'ATT_REQUEST_ENABLED': 'True',
        'META_TRACKING_ENABLED': '0',
        'META_ADVERTISER_ID_ENABLED': 'yes',
      });
      expect(r.issues.where((i) => i.code == 'unknown_define'), isEmpty);
      expect(r.config.appleSignInEnabled, isTrue);
      expect(r.config.attRequestEnabled, isTrue);
      expect(r.config.metaTrackingEnabled, isFalse);
      expect(r.config.metaAdvertiserIdEnabled, isTrue);
    });

    test('the advertiser-ID define is off unless the build says true', () {
      final unset = validateBuildDefines(<String, Object?>{});
      expect(unset.config.metaAdvertiserIdEnabled, isFalse);
      final off = validateBuildDefines(
          <String, Object?>{'META_ADVERTISER_ID_ENABLED': false});
      expect(off.config.metaAdvertiserIdEnabled, isFalse);
      final on = validateBuildDefines(
          <String, Object?>{'META_ADVERTISER_ID_ENABLED': 'true'});
      expect(on.config.metaAdvertiserIdEnabled, isTrue);
      expect(on.config.describe()['metaAdvertiserIdEnabled'], isTrue);
    });

    test('a value that is not a boolean is a warning, and an error in release',
        () {
      final dev = validateBuildDefines(<String, Object?>{
        'APPLE_SIGN_IN_ENABLED': 'ture',
      });
      final devIssue =
          dev.issues.singleWhere((i) => i.code == 'bool_define_invalid');
      expect(devIssue.field, 'APPLE_SIGN_IN_ENABLED');
      expect(dev.issues.errors.map((i) => i.code),
          isNot(contains('bool_define_invalid')));
      expect(dev.config.appleSignInEnabled, isFalse);

      final release = validateBuildDefines(<String, Object?>{
        'APP_ENV': 'production',
        'META_TRACKING_ENABLED': 'sure',
      }, release: true);
      expect(release.issues.errors.map((i) => i.code),
          contains('bool_define_invalid'));

      // The advertiser-ID switch is validated like the other three: a typo
      // must not silently ship a build without the collection asked for.
      final typo = validateBuildDefines(<String, Object?>{
        'APP_ENV': 'production',
        'META_ADVERTISER_ID_ENABLED': 'ture',
      }, release: true);
      final issue =
          typo.issues.singleWhere((i) => i.code == 'bool_define_invalid');
      expect(issue.field, 'META_ADVERTISER_ID_ENABLED');
      expect(typo.config.metaAdvertiserIdEnabled, isFalse);
    });

    test('a recognised value raises no issue', () {
      final r = validateBuildDefines(<String, Object?>{
        'APPLE_SIGN_IN_ENABLED': 'false',
        'ATT_REQUEST_ENABLED': true,
        'META_TRACKING_ENABLED': ' YES ',
        'META_ADVERTISER_ID_ENABLED': 'off',
      });
      expect(r.issues.where((i) => i.code == 'bool_define_invalid'), isEmpty);
    });
  });

  group('CapabilityGates', () {
    test('the default (template) gates allow nothing', () {
      const gates = CapabilityGates();
      expect(
          gates.showAppleSignIn(
              backendEnabled: true, platform: TargetPlatform.iOS),
          isFalse);
      expect(gates.showGoogleSignIn(backendEnabled: true), isFalse);
      expect(gates.requestsTrackingPermission, isFalse);
      expect(gates.startsMetaTracking, isFalse);
      expect(gates.collectsAdvertiserId, isFalse);
    });

    test('fromBuild reflects the binary: off in the template build', () {
      final gates = CapabilityGates.fromBuild();
      expect(gates.requestsTrackingPermission, isFalse);
      expect(gates.startsMetaTracking, isFalse);
      expect(gates.collectsAdvertiserId, isFalse);
      expect(
          gates.showAppleSignIn(
              backendEnabled: true, platform: TargetPlatform.iOS),
          isFalse);
      expect(gates.showGoogleSignIn(backendEnabled: true), isFalse,
          reason: 'no GOOGLE_SERVER_CLIENT_ID in the template');
    });

    group('Sign in with Apple needs the build, the shop and iOS', () {
      for (final build in [false, true]) {
        for (final backend in [false, true]) {
          for (final platform in TargetPlatform.values) {
            final expected = build && backend && platform == TargetPlatform.iOS;
            test('build=$build shop=$backend $platform -> $expected', () {
              expect(
                  CapabilityGates(appleSignInEnabled: build).showAppleSignIn(
                      backendEnabled: backend, platform: platform),
                  expected);
            });
          }
        }
      }
    });

    group('Sign in with Google needs a client id and the shop', () {
      for (final id in ['', '   ', _googleId]) {
        for (final backend in [false, true]) {
          final expected = id.trim().isNotEmpty && backend;
          test('id="$id" shop=$backend -> $expected', () {
            expect(
                CapabilityGates(googleServerClientId: id)
                    .showGoogleSignIn(backendEnabled: backend),
                expected);
          });
        }
      }
    });

    test('hasSocialSignIn is true when either button would appear', () {
      bool has(CapabilityGates g, {bool google = true, bool apple = true}) =>
          g.hasSocialSignIn(
              googleBackendEnabled: google,
              appleBackendEnabled: apple,
              platform: TargetPlatform.iOS);
      expect(has(const CapabilityGates()), isFalse);
      expect(
          has(const CapabilityGates(googleServerClientId: _googleId)), isTrue);
      expect(has(const CapabilityGates(appleSignInEnabled: true)), isTrue);
      expect(has(const CapabilityGates(appleSignInEnabled: true), apple: false),
          isFalse);
      expect(
          const CapabilityGates(appleSignInEnabled: true).hasSocialSignIn(
              googleBackendEnabled: true,
              appleBackendEnabled: true,
              platform: TargetPlatform.android),
          isFalse);
    });

    test('the ATT prompt and Meta tracking follow their own flags only', () {
      expect(
          const CapabilityGates(attRequestEnabled: true)
              .requestsTrackingPermission,
          isTrue);
      expect(const CapabilityGates(attRequestEnabled: true).startsMetaTracking,
          isFalse);
      expect(
          const CapabilityGates(metaTrackingEnabled: true).startsMetaTracking,
          isTrue);
      expect(
          const CapabilityGates(metaTrackingEnabled: true)
              .requestsTrackingPermission,
          isFalse);
    });

    test('the advertiser-ID switch is its own flag, independent of the rest',
        () {
      const only = CapabilityGates(metaAdvertiserIdEnabled: true);
      expect(only.collectsAdvertiserId, isTrue);
      expect(only.startsMetaTracking, isFalse);
      expect(only.requestsTrackingPermission, isFalse);
      const others = CapabilityGates(
          attRequestEnabled: true,
          metaTrackingEnabled: true,
          appleSignInEnabled: true);
      expect(others.collectsAdvertiserId, isFalse);
    });

    group('the ATT prompt is iOS only', () {
      for (final att in [false, true]) {
        for (final platform in TargetPlatform.values) {
          final expected = att && platform == TargetPlatform.iOS;
          test('att=$att $platform -> $expected', () {
            expect(
                CapabilityGates(attRequestEnabled: att)
                    .showsTrackingPrompt(platform: platform),
                expected);
          });
        }
      }
    });
  });
}
