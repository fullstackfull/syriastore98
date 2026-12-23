import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/firebase/merchant_build_check.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

Map<String, Object?> _defines() => {
      ...jsonDecode(File('white_label/release.example.json').readAsStringSync())
          as Map<String, Object?>,
      // The fictional merchant's Firebase client configuration, consistent
      // with test/fixtures/firebase/*.
      'FIREBASE_PROJECT_ID': 'acme-shop-1a2b3',
      'FIREBASE_MESSAGING_SENDER_ID': '482915037264',
      'FIREBASE_ANDROID_APP_ID': '1:482915037264:android:a1b2c3d4e5f60718',
      'FIREBASE_IOS_APP_ID': '1:482915037264:ios:9f8e7d6c5b4a3210',
      'FIREBASE_ANDROID_API_KEY': 'AIzaSyFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKE0',
      'FIREBASE_IOS_API_KEY': 'AIzaSyFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKE0',
      'GOOGLE_SERVER_CLIENT_ID':
          '482915037264-webfakeclient.apps.googleusercontent.com',
    };

String _json() =>
    File('test/fixtures/firebase/acme.google-services.json').readAsStringSync();
String _plist() => File('test/fixtures/firebase/acme.GoogleService-Info.plist')
    .readAsStringSync();

List<String> _errors(MerchantBuildReport r) =>
    r.issues.errors.map((i) => i.code).toList();

void main() {
  group('one call checks defines, Firebase files and the rules of a release',
      () {
    test('a consistent fictional merchant passes the strictest rules', () {
      final r = checkMerchantBuild(
        defines: _defines(),
        release: true,
        requireStoreKey: true,
        pubspecVersion: '1.0.0',
        androidGoogleServicesJson: _json(),
        iosGoogleServiceInfoPlist: _plist(),
      );
      expect(r.issues.hasErrors, isFalse, reason: r.issues.join('\n'));
    });

    test('another merchant\'s Firebase file is refused', () {
      final rival = _json()
          .replaceAll('acme-shop-1a2b3', 'rival-shop-4d5e6')
          .replaceAll('482915037264', '731846205599');
      final r = checkMerchantBuild(
        defines: _defines(),
        release: true,
        androidGoogleServicesJson: rival,
        iosGoogleServiceInfoPlist: _plist(),
      );
      expect(_errors(r), contains('firebase_project_id_mismatch'));
      expect(_errors(r), contains('firebase_platform_projects_differ'));
    });

    test(
        'a project the pipeline forbids (another merchant\'s, a former one) is refused',
        () {
      final rival = _defines()..['FIREBASE_PROJECT_ID'] = 'rival-shop-4d5e6';
      final r = checkMerchantBuild(
        defines: rival,
        release: true,
        androidGoogleServicesJson:
            _json().replaceAll('acme-shop-1a2b3', 'rival-shop-4d5e6'),
        iosGoogleServiceInfoPlist:
            _plist().replaceAll('acme-shop-1a2b3', 'rival-shop-4d5e6'),
        forbiddenProjectIds: {'rival-shop-4d5e6'},
      );
      expect(_errors(r), contains('firebase_project_forbidden'));
    });

    test('defines that disagree with the files are refused', () {
      final r = checkMerchantBuild(
        defines: _defines()
          ..['FIREBASE_ANDROID_APP_ID'] =
              '1:482915037264:android:ffffffffffffffff',
        release: true,
        androidGoogleServicesJson: _json(),
        iosGoogleServiceInfoPlist: _plist(),
      );
      expect(_errors(r), contains('firebase_defines_differ_from_files'));
    });

    test(
        'a foreign API key, bucket or client id next to the merchant\'s ids is refused',
        () {
      final apiKey = 'AIza${'Sy'}RIVALRIVALRIVALRIVALRIVALRIVALRI';
      final foreign = <String, Object?>{
        'FIREBASE_ANDROID_API_KEY': apiKey,
        'FIREBASE_IOS_API_KEY': apiKey,
        'FIREBASE_STORAGE_BUCKET': 'rival-shop-4d5e6.firebasestorage.app',
        'FIREBASE_ANDROID_CLIENT_ID':
            '731846205599-rivalandroidclient.apps.googleusercontent.com',
        'FIREBASE_IOS_CLIENT_ID':
            '731846205599-rivaliosclient.apps.googleusercontent.com',
      };
      for (final entry in foreign.entries) {
        final r = checkMerchantBuild(
          defines: _defines()..[entry.key] = entry.value,
          release: true,
          androidGoogleServicesJson: _json(),
          iosGoogleServiceInfoPlist: _plist(),
        );
        expect(_errors(r), contains('firebase_defines_differ_from_files'),
            reason: entry.key);
      }
    });

    test(
        'there is no default: a release build must set its own Firebase values',
        () {
      const required = [
        'FIREBASE_MESSAGING_SENDER_ID',
        'FIREBASE_ANDROID_APP_ID',
        'FIREBASE_ANDROID_API_KEY',
        'FIREBASE_IOS_APP_ID',
        'FIREBASE_IOS_API_KEY',
      ];
      for (final key in required) {
        final release = checkMerchantBuild(
          defines: _defines()..remove(key),
          release: true,
          androidGoogleServicesJson: _json(),
          iosGoogleServiceInfoPlist: _plist(),
        );
        expect(_errors(release), contains('firebase_define_required'),
            reason: key);
        expect(release.issues.map((i) => i.field), contains(key));

        final dev = checkMerchantBuild(
          defines: _defines()..remove(key),
          androidGoogleServicesJson: _json(),
          iosGoogleServiceInfoPlist: _plist(),
        );
        expect(_errors(dev), isNot(contains('firebase_define_required')),
            reason: '$key: only release builds demand it');
      }
      // The bucket and the OAuth client ids are optional: empty means "none".
      for (final key in [
        'FIREBASE_STORAGE_BUCKET',
        'FIREBASE_ANDROID_CLIENT_ID',
        'FIREBASE_IOS_CLIENT_ID',
      ]) {
        final r = checkMerchantBuild(
          defines: _defines()..remove(key),
          release: true,
          androidGoogleServicesJson: _json(),
          iosGoogleServiceInfoPlist: _plist(),
        );
        expect(r.issues.hasErrors, isFalse, reason: '$key: ${r.issues}');
      }
    });

    test('a release build with no Firebase at all fails (never a fallback)',
        () {
      final bare = <String, Object?>{..._defines()}
        ..removeWhere((k, _) => k.startsWith('FIREBASE_'));
      final r = checkMerchantBuild(defines: bare, release: true);
      expect(_errors(r), contains('firebase_project_id_missing'));
      expect(_errors(r), contains('firebase_define_required'));
    });

    test('without any Firebase file only the defines rules apply', () {
      final r = checkMerchantBuild(defines: _defines(), release: true);
      expect(r.issues.hasErrors, isFalse, reason: r.issues.join('\n'));
    });

    test('the Firebase defines are known keys (no unknown_define typo error)',
        () {
      final r = checkMerchantBuild(defines: _defines(), release: true);
      expect(r.issues.map((i) => i.code), isNot(contains('unknown_define')));
    });
  });

  group('the merchant\'s publishing identity (D-020)', () {
    String publishing() => File('test/fixtures/publishing/acme.publishing.json')
        .readAsStringSync();

    test('the fictional merchant\'s identity passes next to the Firebase files',
        () {
      final r = checkMerchantBuild(
        defines: _defines(),
        release: true,
        requireStoreKey: true,
        requireFirebaseFiles: true,
        requirePublishingIdentity: true,
        pubspecVersion: '1.0.0',
        androidGoogleServicesJson: _json(),
        iosGoogleServiceInfoPlist: _plist(),
        publishingIdentityJson: publishing(),
      );
      expect(r.issues.hasErrors, isFalse, reason: r.issues.join('\n'));
      expect(r.publishing.android!.uploadKeyAlias, 'acme-upload');
    });

    test('a merchant build without the document is refused', () {
      final r = checkMerchantBuild(
        defines: _defines(),
        release: true,
        requirePublishingIdentity: true,
      );
      expect(_errors(r), contains('publishing_identity_required'));
    });

    test('an identity of another application is refused', () {
      final r = checkMerchantBuild(
        defines: _defines()..['ANDROID_APPLICATION_ID'] = 'com.rival.shop',
        release: true,
        publishingIdentityJson: publishing(),
      );
      expect(
          _errors(r), contains('publishing_android_application_id_mismatch'));
    });

    test('a document with a password in it is refused and never echoed', () {
      final tainted = publishing().replaceFirst('"schema": 1',
          '"schema": 1, "store_password": "hunter2-DO-NOT-ECHO"');
      final r = checkMerchantBuild(
        defines: _defines(),
        release: true,
        publishingIdentityJson: tainted,
      );
      expect(_errors(r), contains('publishing_secret_field'));
      expect(r.issues.join('\n'), isNot(contains('hunter2')));
    });

    test('without the document only the other rules apply', () {
      final r = checkMerchantBuild(defines: _defines(), release: true);
      expect(r.issues.map((i) => i.code),
          isNot(contains('publishing_identity_required')));
      expect(r.publishing.android, isNull);
    });
  });

  group('the hashed former-merchant denylist (D-023)', () {
    // Fictional "former merchant": the repository stores only hashes.
    final denylist = LegacyIdentityDenylist([
      DenylistEntry.fromPlain(
          'old_project', 'firebase_project_id', 'hard', 'oldshop-9z8y7'),
      DenylistEntry.fromPlain(
          'old_package', 'package_bundle_id', 'hard', 'com.oldshop.app'),
      DenylistEntry.fromPlain(
          'old_vendor', 'template_vendor', 'soft', 'oldvendor'),
    ]);

    MerchantBuildReport check({
      Map<String, Object?>? defines,
      String? android,
      String? ios,
      String? publishing,
      LegacyIdentityDenylist? list,
    }) =>
        checkMerchantBuild(
          defines: defines ?? _defines(),
          release: true,
          requireStoreKey: true,
          pubspecVersion: '1.0.0',
          androidGoogleServicesJson: android ?? _json(),
          iosGoogleServiceInfoPlist: ios ?? _plist(),
          publishingIdentityJson: publishing,
          legacyDenylist: list ?? denylist,
        );

    test('a clean merchant passes', () {
      expect(check().issues.hasErrors, isFalse,
          reason: check().issues.join('\n'));
    });

    test('a former-merchant value in a define is refused, by id only', () {
      final r = check(defines: {
        ..._defines(),
        'API_BASE_URL': 'https://api.oldshop-9z8y7.example'
      });
      expect(_errors(r), contains('legacy_identity_present'));
      final issue = r.issues.errors
          .firstWhere((i) => i.code == 'legacy_identity_present');
      expect(issue.message, contains('old_project'));
      expect(issue.message, contains('API_BASE_URL'));
      expect(r.issues.join('\n'), isNot(contains('oldshop-9z8y7')));
    });

    test('in the Android Firebase file', () {
      final r = check(
          android: _json().replaceAll('com.acme.shop', 'com.oldshop.app'));
      expect(_errors(r), contains('legacy_identity_present'));
      expect(r.issues.join('\n'), isNot(contains('oldshop')));
    });

    test('in the iOS Firebase file', () {
      final r =
          check(ios: _plist().replaceAll('acme-shop-1a2b3', 'oldshop-9z8y7'));
      expect(_errors(r), contains('legacy_identity_present'));
    });

    test('in the publishing identity', () {
      final r = check(publishing: '{"schema":1,"note":"com.oldshop.app"}');
      expect(_errors(r), contains('legacy_identity_present'));
    });

    test('one entry found twice in one source is reported once', () {
      final r = check(
          publishing:
              '{\n"schema":1,\n"a":"com.oldshop.app",\n"b":"com.oldshop.app"\n}');
      expect(r.issues.errors.where((i) => i.code == 'legacy_identity_present'),
          hasLength(1));
    });

    test('a message that quotes only a soft value is not withheld', () {
      final r =
          check(android: _json().replaceAll('com.acme.shop', 'oldvendor'));
      final mismatch = r.issues.errors
          .firstWhere((i) => i.code == 'firebase_android_package_mismatch');
      expect(mismatch.message, contains('oldvendor'));
      expect(mismatch.message, isNot(contains('withheld')));
    });

    test('a soft finding (template vendor vocabulary) is not an error', () {
      final r = check(publishing: '{"schema":1,"note":"oldvendor"}');
      expect(_errors(r), isNot(contains('legacy_identity_present')));
    });

    test('without a denylist nothing is checked and nothing is claimed', () {
      final r = checkMerchantBuild(
        defines: {
          ..._defines(),
          'API_BASE_URL': 'https://api.oldshop-9z8y7.example'
        },
        release: true,
        androidGoogleServicesJson: _json(),
        iosGoogleServiceInfoPlist: _plist(),
      );
      expect(_errors(r), isNot(contains('legacy_identity_present')));
    });

    test('an empty denylist checks nothing', () {
      final r = check(defines: {
        ..._defines(),
        'API_BASE_URL': 'https://api.oldshop-9z8y7.example'
      }, list: LegacyIdentityDenylist(const []));
      expect(_errors(r), isNot(contains('legacy_identity_present')));
    });
  });
}
