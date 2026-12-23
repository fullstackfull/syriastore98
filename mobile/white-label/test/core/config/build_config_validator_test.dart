import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/core/config/build_config_validator.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/config/template_identity.dart';

Map<String, Object?> _file(String path) =>
    jsonDecode(File(path).readAsStringSync()) as Map<String, Object?>;

List<String> _errors(BuildDefinesReport r) =>
    r.issues.errors.map((i) => i.code).toList();
List<String> _warnings(BuildDefinesReport r) =>
    r.issues.warnings.map((i) => i.code).toList();

void main() {
  final release = _file('white_label/release.example.json');
  final dev = _file('white_label/dev.json');

  group('release validation (BLD-2)', () {
    test('the example merchant release defines pass, strictly', () {
      final r = validateBuildDefines(release,
          release: true, requireStoreKey: true, pubspecVersion: '1.0.0');
      expect(r.issues.hasErrors, isFalse, reason: r.issues.join('\n'));
      expect(r.config.environment.name, 'production');
    });

    test('the developer defaults must not pass as a release build', () {
      final r = validateBuildDefines(dev, release: true);
      expect(_errors(r), contains('release_requires_production'));
      // ...while they are fine for development.
      expect(validateBuildDefines(dev).issues.hasErrors, isFalse);
    });

    test('a release build must say APP_ENV=production explicitly', () {
      final missing = Map.of(release)..remove('APP_ENV');
      expect(_errors(validateBuildDefines(missing, release: true)),
          contains('release_requires_production'));
      for (final value in ['staging', 'development', 'qa', 'produciton', '']) {
        final r =
            validateBuildDefines({...release, 'APP_ENV': value}, release: true);
        expect(_errors(r), contains('release_requires_production'),
            reason: 'APP_ENV="$value"');
      }
      for (final value in ['production', 'prod', ' Production ']) {
        final r =
            validateBuildDefines({...release, 'APP_ENV': value}, release: true);
        expect(_errors(r), isNot(contains('release_requires_production')),
            reason: 'APP_ENV="$value"');
      }
    });

    test(
        'an unknown define is an error in a release (a typo would silently do nothing)',
        () {
      final typo = {...release, 'APP_ENVV': 'production'};
      expect(_errors(validateBuildDefines(typo, release: true)),
          contains('unknown_define'));
      expect(_warnings(validateBuildDefines(typo)), contains('unknown_define'));
      // "$comment" style keys are documentation, not defines.
      expect(
          _errors(
              validateBuildDefines({...release, r'$note': 'x'}, release: true)),
          isNot(contains('unknown_define')));
    });

    test('a retired define is reported, not refused, and is dropped', () {
      // D-044. A merchant pipeline that still passes it is out of date, not
      // broken: failing their store build over a key that was valid when the
      // pipeline was written would be the wrong trade, and the value reaches
      // no compiled-in constant either way.
      expect(retiredDefineKeys, isNotEmpty,
          reason: 'delete this test with the last retired define');
      for (final key in retiredDefineKeys.keys) {
        final withRetired = {...release, key: 'https://news.example.test/feed'};
        final issues = validateBuildDefines(withRetired, release: true);
        expect(_errors(issues), isEmpty, reason: key);
        expect(_warnings(issues), contains('define_retired'), reason: key);
        expect(_errors(issues), isNot(contains('unknown_define')), reason: key);
      }
    });

    test('a release build must not point at a local or private host', () {
      for (final host in [
        'http://localhost:8000',
        'https://10.0.2.2',
        'https://127.0.0.1',
        'https://192.168.1.20',
        'https://172.20.0.5',
        'https://shop.local',
      ]) {
        final r = validateBuildDefines({...release, 'API_BASE_URL': host},
            release: true);
        expect(_errors(r), contains('api_base_url_local_host'), reason: host);
      }
    });

    test('plain http and a trailing slash are errors in a release', () {
      final http = validateBuildDefines(
          {...release, 'API_BASE_URL': 'http://shop.acme-store.test'},
          release: true);
      expect(_errors(http), contains('api_base_url_not_https'));
      final slash = validateBuildDefines(
          {...release, 'API_BASE_URL': 'https://shop.acme-store.test/'},
          release: true);
      expect(_errors(slash), contains('api_base_url_trailing_slash'));
    });

    test('--strict requires a store key', () {
      final noKey = Map.of(release)..remove('STORE_KEY');
      expect(
          _errors(validateBuildDefines(noKey,
              release: true, requireStoreKey: true)),
          contains('store_key_required'));
      expect(_errors(validateBuildDefines(noKey, release: true)),
          isNot(contains('store_key_required')),
          reason: 'the legacy single-shop build has none');
    });

    test('the pubspec version is read with or without quotes and build number',
        () {
      expect(readPubspecVersion('name: x\nversion: 2.1.0+7\n'), '2.1.0');
      expect(readPubspecVersion('version: "2.1.0+1"\n'), '2.1.0');
      expect(readPubspecVersion("version: '2.1.0'\n"), '2.1.0');
      expect(readPubspecVersion('version: 2.1.0 # bumped\n'), '2.1.0');
      expect(readPubspecVersion('\r\nversion: 2.1.0\r\n'), '2.1.0');
      // only the top-level key counts, not a nested one
      expect(readPubspecVersion('dependencies:\n  version: 9.9.9\n'), isNull);
      expect(readPubspecVersion('name: x\n'), isNull);
      expect(readPubspecVersion('version: not-a-version\n'), isNull);
    });

    test('a store build that cannot read the pubspec version fails closed', () {
      final r = validateBuildDefines(release,
          release: true, requirePubspecVersion: true);
      expect(_errors(r), contains('pubspec_version_unreadable'));
      expect(
          _errors(validateBuildDefines(release,
              release: true,
              requirePubspecVersion: true,
              pubspecVersion: '1.0.0')),
          isNot(contains('pubspec_version_unreadable')));
      expect(_errors(validateBuildDefines(release, release: true)),
          isNot(contains('pubspec_version_unreadable')),
          reason: 'unit callers without a pubspec are unchanged');
    });

    test('a blank STORE_KEY is no store key', () {
      for (final blank in ['', '   ', '\t', ' \n ']) {
        expect(
            _errors(validateBuildDefines({...release, 'STORE_KEY': blank},
                release: true, requireStoreKey: true)),
            contains('store_key_required'),
            reason: 'STORE_KEY=${blank.codeUnits}');
      }
    });

    test('template placeholders in the native identity are errors', () {
      final r = validateBuildDefines(
          {...release, 'ANDROID_APPLICATION_ID': 'com.example.app'},
          release: true);
      expect(_errors(r), contains('android_application_id_placeholder'));
    });

    test('APP_VERSION must equal the pubspec version when it is known', () {
      final r = validateBuildDefines({...release, 'APP_VERSION': '2.0.1'},
          release: true, pubspecVersion: '1.0.0');
      expect(_errors(r), contains('app_version_pubspec_mismatch'));
      expect(
          _errors(validateBuildDefines(release,
              release: true, pubspecVersion: '1.0.0')),
          isNot(contains('app_version_pubspec_mismatch')));
    });

    test('values that are not scalars are rejected, numbers are accepted', () {
      final r = validateBuildDefines({
        ...release,
        'PUSH_TOPIC': ['a'],
        'APP_SLOGAN': 12,
      }, release: true);
      expect(_errors(r), contains('define_not_scalar'));
      final ok =
          validateBuildDefines({...release, 'APP_SLOGAN': 12}, release: true);
      expect(ok.config.slogan, '12');
    });

    test(
        'missing keys fall back to the template defaults, like a build, and '
        'the template is refused as a release', () {
      final r = validateBuildDefines({'APP_ENV': 'production'}, release: true);
      expect(r.config.appName, TemplateIdentity.appName);
      expect(r.config.apiBaseUrl, TemplateIdentity.apiBaseUrl);
      final codes = _errors(r);
      expect(codes, contains('template_identity_in_release'));
      expect(codes, contains('firebase_project_id_missing'));
      expect(codes, contains('firebase_define_required'));
    });
  });

  group('PDF_PREVIEW_ENGINE (LIC-3)', () {
    test('defaults to the current viewer and is a known define', () {
      expect(BuildDefines.pdfPreviewEngine, 'syncfusion');
      expect(buildDefineKeys, contains('PDF_PREVIEW_ENGINE'));
    });

    test('both engines are accepted, in any case', () {
      for (final engine in ['syncfusion', 'native', 'Native', ' NATIVE ']) {
        final r = validateBuildDefines(
            {...release, 'PDF_PREVIEW_ENGINE': engine},
            release: true, requireStoreKey: true, pubspecVersion: '1.0.0');
        expect(r.issues.hasErrors, isFalse, reason: '$engine: ${r.issues}');
      }
    });

    test('anything else is refused rather than silently ignored', () {
      for (final engine in ['pdfx', 'syncfusoin', '', 'true']) {
        final r = validateBuildDefines(
            {...release, 'PDF_PREVIEW_ENGINE': engine},
            release: true);
        expect(_errors(r), contains('pdf_preview_engine_invalid'),
            reason: '"$engine"');
      }
    });
  });
}
