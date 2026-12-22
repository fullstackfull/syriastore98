import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/firebase/firebase_client_config.dart';

String _json() =>
    File('test/fixtures/firebase/acme.google-services.json').readAsStringSync();
String _plist() => File('test/fixtures/firebase/acme.GoogleService-Info.plist')
    .readAsStringSync();

List<String> _codes(List<ConfigIssue> issues) =>
    issues.map((i) => i.code).toList();
List<String> _errors(List<ConfigIssue> issues) =>
    issues.errors.map((i) => i.code).toList();

FirebaseCheck _check({
  String? expectedAndroidAppId,
  String? expectedIosAppId,
  String? expectedSenderId,
  String? expectedAndroidApiKey,
  String? expectedIosApiKey,
  String? expectedStorageBucket,
  String? expectedAndroidClientId,
  String? expectedIosClientId,
  String? androidJson,
  String? iosPlist,
  String projectId = 'acme-shop-1a2b3',
  String androidId = 'com.acme.shop',
  String iosId = 'com.acme.shop',
  String googleServerClientId = '',
  Set<String> forbidden = const {},
  bool release = false,
}) =>
    checkFirebaseFiles(
      androidGoogleServicesJson: androidJson ?? _json(),
      iosGoogleServiceInfoPlist: iosPlist ?? _plist(),
      expectedProjectId: projectId,
      androidApplicationId: androidId,
      iosBundleId: iosId,
      googleServerClientId: googleServerClientId,
      forbiddenProjectIds: forbidden,
      release: release,
      expectedAndroidAppId: expectedAndroidAppId,
      expectedIosAppId: expectedIosAppId,
      expectedMessagingSenderId: expectedSenderId,
      expectedAndroidApiKey: expectedAndroidApiKey,
      expectedIosApiKey: expectedIosApiKey,
      expectedStorageBucket: expectedStorageBucket,
      expectedAndroidClientId: expectedAndroidClientId,
      expectedIosClientId: expectedIosClientId,
    );

/// A PEM-armoured private key shape, assembled at run time so this file holds
/// no key-shaped literal for the secret scanner to (rightly) flag. The body is
/// not a key.
String _pem(String newline) {
  const dashes = '-----';
  return '${dashes}BEGIN PRIVATE KEY$dashes${newline}MIIE$newline'
      '${dashes}END PRIVATE KEY$dashes$newline';
}

void main() {
  group('parsing the merchant\'s own client files', () {
    test('google-services.json yields the registration', () {
      final r = parseGoogleServicesJson(_json());
      expect(r.issues, isEmpty);
      final app = r.registrations.single;
      expect(app.platform, FirebasePlatformKind.android);
      expect(app.projectId, 'acme-shop-1a2b3');
      expect(app.projectNumber, '482915037264');
      expect(app.appId, '1:482915037264:android:a1b2c3d4e5f60718');
      expect(app.applicationId, 'com.acme.shop');
      expect(app.apiKey, startsWith('AIza'));
      expect(app.oauthClientIds, hasLength(2));
    });

    test('GoogleService-Info.plist yields the registration', () {
      final r = parseGoogleServiceInfoPlist(_plist());
      expect(r.issues, isEmpty);
      final app = r.registrations.single;
      expect(app.platform, FirebasePlatformKind.ios);
      expect(app.projectId, 'acme-shop-1a2b3');
      expect(app.projectNumber, '482915037264');
      expect(app.appId, '1:482915037264:ios:9f8e7d6c5b4a3210');
      expect(app.applicationId, 'com.acme.shop');
    });

    test('a file with several Android clients (flavours) lists all of them',
        () {
      final decoded = jsonDecode(_json()) as Map<String, Object?>;
      final client = (decoded['client'] as List).single as Map<String, Object?>;
      final second = jsonDecode(jsonEncode(client)) as Map<String, Object?>;
      (second['client_info'] as Map)['mobilesdk_app_id'] =
          '1:482915037264:android:0000aaaa1111bbbb';
      ((second['client_info'] as Map)['android_client_info']
          as Map)['package_name'] = 'com.acme.shop.staging';
      (decoded['client'] as List).add(second);
      final r = parseGoogleServicesJson(jsonEncode(decoded));
      expect(r.registrations.map((a) => a.applicationId),
          ['com.acme.shop', 'com.acme.shop.staging']);
    });

    test('garbage never throws, it is reported', () {
      for (final bad in ['', 'not json', '[]', '{"client": 5}']) {
        final r = parseGoogleServicesJson(bad);
        expect(r.registrations, isEmpty, reason: bad);
        expect(_errors(r.issues), isNotEmpty, reason: bad);
      }
      for (final bad in ['', 'nothing', '<plist><dict></dict></plist>']) {
        final r = parseGoogleServiceInfoPlist(bad);
        expect(r.registrations, isEmpty, reason: bad);
        expect(_errors(r.issues), isNotEmpty, reason: bad);
      }
    });
  });

  group('the plist is read like a property list, not searched like text', () {
    // A real parser (plistlib; FirebaseCore) reads the TOP-LEVEL dictionary
    // only, so a decoy hidden anywhere else must not change what is validated
    // (second review 49).
    const acme = <String, String>{
      'API_KEY': 'AIzaSyFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKE0',
      'GCM_SENDER_ID': '482915037264',
      'BUNDLE_ID': 'com.acme.shop',
      'PROJECT_ID': 'acme-shop-1a2b3',
      'GOOGLE_APP_ID': '1:482915037264:ios:9f8e7d6c5b4a3210',
    };

    // The fixture re-pointed at another project (what the app is really
    // built against), with [extra] spliced in before the closing tags.
    String otherProject({String extra = '', String before = ''}) {
      var t = _plist()
          .replaceAll('acme-shop-1a2b3', 'other-9z8y7')
          .replaceAll('482915037264', '111222333444')
          .replaceAll('com.acme.shop', 'com.other.app');
      t = t.replaceFirst('<plist', '$before<plist');
      return t.replaceFirst('</dict>', '$extra</dict>');
    }

    String decoyPairs() => [
          for (final e in acme.entries)
            '<key>${e.key}</key><string>${e.value}</string>'
        ].join();

    FirebaseAppRegistration only(String text) {
      final r = parseGoogleServiceInfoPlist(text);
      expect(r.issues, isEmpty, reason: r.issues.join('\n'));
      return r.registrations.single;
    }

    test('a comment repeating the manifest\'s own values changes nothing', () {
      final text = otherProject(extra: '<!-- ${decoyPairs()} -->');
      final app = only(text);
      expect(app.projectId, 'other-9z8y7');
      expect(app.applicationId, 'com.other.app');
      // ... so the consistency check sees the other project, as the app will
      final c = _check(iosPlist: text);
      expect(_errors(c.issues), contains('firebase_ios_bundle_mismatch'));
    });

    test('a comment after the last element and before the root change nothing',
        () {
      for (final text in [
        '${otherProject()}\n<!-- ${decoyPairs()} -->',
        otherProject(before: '<!-- ${decoyPairs()} -->\n'),
        otherProject(extra: '<!-- <key>PROJECT_ID</key> -->'),
      ]) {
        expect(only(text).projectId, 'other-9z8y7');
      }
    });

    test('a nested dictionary is not the top-level dictionary', () {
      final text =
          otherProject(extra: '<key>DECOY</key><dict>${decoyPairs()}</dict>');
      expect(only(text).projectId, 'other-9z8y7');
      final inArray = otherProject(
          extra: '<key>DECOY</key><array><dict>${decoyPairs()}</dict></array>');
      expect(only(inArray).projectId, 'other-9z8y7');
    });

    test('a CDATA section outside a value is ignored', () {
      final text = otherProject(extra: '<![CDATA[${decoyPairs()}]]>');
      expect(only(text).projectId, 'other-9z8y7');
    });

    test('CDATA inside a value is that value\'s text', () {
      final text = _plist().replaceFirst('<string>acme-shop-1a2b3</string>',
          '<string>acme-<![CDATA[shop-1a2b3]]></string>');
      expect(only(text).projectId, 'acme-shop-1a2b3');
      final split = _plist().replaceFirst('<string>acme-shop-1a2b3</string>',
          '<string>acme-shop-1a2b3<![CDATA[-evil]]></string>');
      expect(only(split).projectId, 'acme-shop-1a2b3-evil');
    });

    test('the DOCTYPE, even with an internal subset, is ignored', () {
      final text = _plist().replaceFirst(RegExp(r'<!DOCTYPE[^>]*>'),
          '<!DOCTYPE plist [ <!ENTITY decoy "${decoyPairs().replaceAll('<', '&#60;')}"> <!-- ${decoyPairs()} --> ]>');
      expect(only(text).projectId, 'acme-shop-1a2b3');
    });

    test('a value that names another key is just a value', () {
      // text that merely LOOKS like markup is escaped in a real plist
      final text = _plist().replaceFirst('<string>com.acme.shop</string>',
          '<string>&lt;key&gt;PROJECT_ID&lt;/key&gt;&lt;string&gt;evil&lt;/string&gt;</string>');
      final app = only(text);
      expect(app.projectId, 'acme-shop-1a2b3');
      expect(app.applicationId, contains('<key>PROJECT_ID</key>'));
    });

    test('markup inside a string value is not a valid plist', () {
      final text = _plist().replaceFirst('<string>com.acme.shop</string>',
          '<string>x<key>PROJECT_ID</key><string>evil</string></string>');
      final r = parseGoogleServiceInfoPlist(text);
      expect(r.registrations, isEmpty);
      expect(_codes(r.issues), contains('firebase_file_unreadable'));
    });

    test('a key that occurs twice at the top level is refused', () {
      final text = _plist().replaceFirst('</dict>',
          '<key>PROJECT_ID</key><string>acme-shop-1a2b3</string></dict>');
      final r = parseGoogleServiceInfoPlist(text);
      expect(r.registrations, isEmpty);
      expect(_codes(r.issues), contains('firebase_plist_duplicate_key'));
    });

    test('entity references are decoded like a plist reader decodes them', () {
      final text = _plist().replaceFirst('<string>com.acme.shop</string>',
          '<string>com&#46;acme&#x2E;shop&amp;&lt;</string>');
      expect(only(text).applicationId, 'com.acme.shop&<');
      final unknown = _plist().replaceFirst('<string>com.acme.shop</string>',
          '<string>com.&decoy;.shop</string>');
      expect(_codes(parseGoogleServiceInfoPlist(unknown).issues),
          contains('firebase_file_unreadable'));
    });

    test('a self-closing string is an empty value', () {
      final text =
          _plist().replaceFirst('<string>com.acme.shop</string>', '<string/>');
      final r = parseGoogleServiceInfoPlist(text);
      expect(r.registrations, isEmpty);
      expect(_codes(r.issues), contains('firebase_file_incomplete'));
    });

    test('a non-string value is not taken as a string', () {
      final text = _plist().replaceFirst(
          '<key>PROJECT_ID</key>\n\t<string>acme-shop-1a2b3</string>',
          '<key>PROJECT_ID</key><true/><string>acme-shop-1a2b3</string>');
      final r = parseGoogleServiceInfoPlist(text);
      expect(r.registrations, isEmpty);
      expect(_codes(r.issues), contains('firebase_file_incomplete'));
    });

    test('malformed files are reported, never thrown', () {
      for (final bad in [
        '',
        'nothing',
        '<plist><dict>',
        '<plist><dict><key>PROJECT_ID</key></dict></plist>',
        '<!-- unterminated <plist><dict></dict></plist>',
        '<plist><dict><![CDATA[ never closed </dict></plist>',
        '<?xml version="1.0"?><plist><dict><key>A</key><string>b</dict></plist>',
        '<plist><dict></plist></dict>',
        '<plist><dict></dict></plist><plist><dict></dict></plist>',
        '</plist>',
        '<plist version="1.0"><dict><key>A</key><string>&#xFFFFFFFFFF;</string></dict></plist>',
        '<plist><dict><key>A</key><string>&#0;</string></dict></plist>',
        '<' * 5000,
        '<plist>' * 5000,
        '<dict>' * 5000,
      ]) {
        late FirebaseParseResult r;
        expect(() => r = parseGoogleServiceInfoPlist(bad), returnsNormally,
            reason: bad.length > 60 ? bad.substring(0, 60) : bad);
        expect(r.registrations, isEmpty);
        expect(_errors(r.issues), isNotEmpty);
      }
    });

    test('a 1 MB file is read in linear time', () {
      final big = _plist().replaceFirst(
          '</dict>',
          List.generate(15000, (i) => '<key>K$i</key><string>v$i</string>')
                  .join() +
              '</dict>');
      final clock = Stopwatch()..start();
      expect(only(big).projectId, 'acme-shop-1a2b3');
      expect(clock.elapsed, lessThan(const Duration(seconds: 5)));
    });
  });

  group('server-side credentials never belong in a client file (D-019)', () {
    test('a service-account document is rejected', () {
      for (final secret in [
        '"type": "service_account"',
        '"private_key": "${_pem(r'\n')}"',
        '"private_key_id": "abcdef"',
        '"client_secret": "shh"',
      ]) {
        final tainted = _json().replaceFirst('"configuration_version": "1"',
            '"configuration_version": "1", $secret');
        final c = _check(androidJson: tainted);
        expect(
            _errors(c.issues), contains('firebase_admin_credentials_present'),
            reason: secret);
        // The message must not echo the secret.
        expect(c.issues.join('\n'), isNot(contains('MIIE')));
        expect(c.issues.join('\n'), isNot(contains('shh')));
      }
    });

    test('a PEM block in the plist is rejected', () {
      final tainted = _plist().replaceFirst(
          '</dict>', '<key>X</key><string>${_pem('')}</string></dict>');
      expect(_errors(_check(iosPlist: tainted).issues),
          contains('firebase_admin_credentials_present'));
    });
  });

  group('messages never echo more than a short, non-secret piece of a file',
      () {
    // Assembled at run time: no key-shaped literal in this file.
    final blob =
        base64.encode(List<int>.generate(600, (i) => (i * 37 + 11) & 0xff));
    final github = ['gh', 'p_', 'aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789'].join();

    String text(List<ConfigIssue> issues) =>
        issues.map((i) => '${i.message} ${i.field ?? ''}').join('\n');

    test('an 800 character package name in google-services.json', () {
      final tainted = _json().replaceFirst(
          '"package_name": "com.acme.shop"', '"package_name": "$blob"');
      expect(tainted, isNot(_json()));
      final c = _check(androidJson: tainted);
      final issue = c.issues
          .firstWhere((i) => i.code == 'firebase_android_package_mismatch');
      expect(issue.message.length, lessThan(220));
      expect(text(c.issues), isNot(contains(blob.substring(0, 30))));
      expect(issue.message, contains('com.acme.shop'));
    });

    test('a long bundle id in the plist is cut', () {
      final long = 'com.${'a' * 300}.app';
      final c = _check(
          iosPlist: _plist().replaceFirst(
              '<string>com.acme.shop</string>', '<string>$long</string>'));
      final issue =
          c.issues.firstWhere((i) => i.code == 'firebase_ios_bundle_mismatch');
      expect(issue.message, isNot(contains('a' * 100)));
      expect(issue.message.length, lessThan(220));
    });

    test('a token-shaped package name is redacted', () {
      final c = _check(
          androidJson: _json().replaceFirst(
              '"package_name": "com.acme.shop"', '"package_name": "$github"'));
      expect(text(c.issues), isNot(contains('aBcDeFgH')));
      expect(text(c.issues), contains('<redacted>'));
    });

    test('a long project id of the file is cut in the project mismatch', () {
      final long = 'p${'z' * 200}';
      final tainted = _json().replaceAll('acme-shop-1a2b3', long);
      final c = _check(androidJson: tainted);
      expect(_errors(c.issues), contains('firebase_project_id_mismatch'));
      expect(text(c.issues), isNot(contains('z' * 100)));
    });

    test('the build\'s own ids are cut too (they may be long and hostile)', () {
      final c = _check(androidId: 'com.${'q' * 300}.app');
      expect(text(c.issues), isNot(contains('q' * 100)));
    });

    test('a message about ordinary ids keeps them readable', () {
      final c = _check(androidId: 'com.rival.app');
      final issue = c.issues
          .firstWhere((i) => i.code == 'firebase_android_package_mismatch');
      expect(issue.message, contains('"com.acme.shop"'));
      expect(issue.message, contains('"com.rival.app"'));
    });
  });

  group('consistency of one merchant\'s Firebase configuration', () {
    test('the fixture is consistent', () {
      final c = _check(
          googleServerClientId:
              '482915037264-webfakeclient.apps.googleusercontent.com');
      expect(c.issues.hasErrors, isFalse, reason: c.issues.join('\n'));
    });

    test('the project id must equal FIREBASE_PROJECT_ID', () {
      expect(_errors(_check(projectId: 'other-project-9z8y7').issues),
          contains('firebase_project_id_mismatch'));
    });

    test('Android and iOS files of different projects are refused (no mixing)',
        () {
      final other = _plist()
          .replaceAll('acme-shop-1a2b3', 'rival-shop-4d5e6')
          .replaceAll('482915037264', '731846205599');
      final c = _check(iosPlist: other);
      expect(_errors(c.issues), contains('firebase_platform_projects_differ'));
    });

    test(
        'the Android package must equal ANDROID_APPLICATION_ID, naming what was found',
        () {
      final c = _check(androidId: 'com.rival.app');
      final issue = c.issues
          .firstWhere((i) => i.code == 'firebase_android_package_mismatch');
      expect(issue.isError, isTrue);
      expect(issue.message, contains('com.rival.app'));
      expect(issue.message, contains('com.acme.shop'));
    });

    test('the iOS bundle id must equal IOS_BUNDLE_ID', () {
      expect(_errors(_check(iosId: 'com.rival.app').issues),
          contains('firebase_ios_bundle_mismatch'));
    });

    test('app ids must belong to the project number and the platform', () {
      final wrongNumber = _json()
          .replaceFirst('1:482915037264:android:', '1:999999999999:android:');
      expect(_errors(_check(androidJson: wrongNumber).issues),
          contains('firebase_app_id_project_mismatch'));
      final wrongPlatform = _plist()
          .replaceFirst('1:482915037264:ios:', '1:482915037264:android:');
      expect(_errors(_check(iosPlist: wrongPlatform).issues),
          contains('firebase_app_id_platform_mismatch'));
    });

    test('an API key that is not a Google API key is refused', () {
      final bad = _json()
          .replaceFirst('AIzaSyFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKE0', 'not-a-key');
      expect(_errors(_check(androidJson: bad).issues),
          contains('firebase_api_key_invalid'));
    });

    test('template placeholders are refused', () {
      final bad = _json().replaceFirst('acme-shop-1a2b3', 'YOUR_PROJECT_ID');
      expect(
          _errors(
              _check(androidJson: bad, projectId: 'YOUR_PROJECT_ID').issues),
          contains('firebase_placeholder'));
    });

    test('a retired or other merchant\'s project is refused when listed', () {
      final c = _check(forbidden: {'acme-shop-1a2b3'});
      expect(_errors(c.issues), contains('firebase_project_forbidden'));
    });

    test(
        'the Google Sign-In server client id must belong to the same project number (OI-003)',
        () {
      final mismatch = _check(
          googleServerClientId: '731846205599-abc.apps.googleusercontent.com');
      expect(_codes(mismatch.issues),
          contains('google_server_client_id_project_mismatch'));
      // A warning while developing, an error for a release.
      expect(
          mismatch.issues
              .firstWhere(
                  (i) => i.code == 'google_server_client_id_project_mismatch')
              .isError,
          isFalse);
      final release = _check(
          googleServerClientId: '731846205599-abc.apps.googleusercontent.com',
          release: true);
      expect(_errors(release.issues),
          contains('google_server_client_id_project_mismatch'));
      // No Google Sign-In configured: nothing to compare.
      expect(_codes(_check().issues),
          isNot(contains('google_server_client_id_project_mismatch')));
    });

    test('project numbers are masked in messages (public CI logs)', () {
      final c = _check(
          googleServerClientId: '731846205599-abc.apps.googleusercontent.com',
          release: true);
      final text = c.issues.join('\n');
      expect(text, isNot(contains('482915037264')));
      expect(text, isNot(contains('731846205599')));
    });

    test(
        'the build defines must agree with the files (one source of truth per merchant)',
        () {
      final ok = _check(
          expectedAndroidAppId: '1:482915037264:android:a1b2c3d4e5f60718',
          expectedIosAppId: '1:482915037264:ios:9f8e7d6c5b4a3210',
          expectedSenderId: '482915037264');
      expect(ok.issues.hasErrors, isFalse, reason: ok.issues.join('\n'));

      for (final c in [
        _check(expectedAndroidAppId: '1:482915037264:android:ffffffffffffffff'),
        _check(expectedIosAppId: '1:482915037264:ios:ffffffffffffffff'),
        _check(expectedSenderId: '731846205599'),
      ]) {
        expect(
            _errors(c.issues), contains('firebase_defines_differ_from_files'));
        expect(c.issues.join('\n'), isNot(contains('731846205599')),
            reason: 'numbers stay masked');
      }
    });

    test(
        'API keys, storage bucket and OAuth client ids in the defines must agree with the files too',
        () {
      const fileKey = 'AIzaSyFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKE0';
      const otherKey = 'AIzaSyOTHEROTHEROTHEROTHEROTHEROTHEROTH';
      final ok = _check(
        expectedAndroidApiKey: fileKey,
        expectedIosApiKey: fileKey,
        expectedStorageBucket: 'acme-shop-1a2b3.firebasestorage.app',
        expectedAndroidClientId:
            '482915037264-androidfakeclient.apps.googleusercontent.com',
        expectedIosClientId:
            '482915037264-iosfakeclient.apps.googleusercontent.com',
      );
      expect(ok.issues.hasErrors, isFalse, reason: ok.issues.join('\n'));

      final wrong = <String, FirebaseCheck>{
        'android key': _check(expectedAndroidApiKey: otherKey),
        'ios key': _check(expectedIosApiKey: otherKey),
        'bucket': _check(
            expectedStorageBucket: 'rival-shop-4d5e6.firebasestorage.app'),
        'ios client id (the plist lists its own)': _check(
            expectedIosClientId:
                '482915037264-someotherclient.apps.googleusercontent.com'),
        'android client id of another project': _check(
            expectedAndroidClientId:
                '731846205599-ik9p.apps.googleusercontent.com'),
        'ios client id of another project': _check(
            expectedIosClientId:
                '731846205599-7gff.apps.googleusercontent.com'),
      };
      for (final entry in wrong.entries) {
        expect(_errors(entry.value.issues),
            contains('firebase_defines_differ_from_files'),
            reason: entry.key);
        expect(entry.value.issues.join('\n'), isNot(contains(otherKey)),
            reason: '${entry.key}: keys stay masked');
      }
    });

    test(
        'an iOS client id of another project is refused even without a plist CLIENT_ID',
        () {
      final plist = _plist().replaceAll(
          RegExp(r'<key>CLIENT_ID</key>\s*<string>[^<]*</string>'), '');
      expect(plist, isNot(contains('<key>CLIENT_ID</key>')));
      final c = _check(
          iosPlist: plist,
          expectedIosClientId: '731846205599-7gff.apps.googleusercontent.com');
      expect(_errors(c.issues), contains('firebase_defines_differ_from_files'));
    });

    test('an explicitly empty client id is a choice, not another project\'s id',
        () {
      final c = _check(expectedAndroidClientId: '', expectedIosClientId: '');
      expect(c.issues.hasErrors, isFalse, reason: c.issues.join('\n'));
    });

    test('a missing platform file is reported, not assumed fine', () {
      final noIos = checkFirebaseFiles(
        androidGoogleServicesJson: _json(),
        iosGoogleServiceInfoPlist: null,
        expectedProjectId: 'acme-shop-1a2b3',
        androidApplicationId: 'com.acme.shop',
        iosBundleId: 'com.acme.shop',
      );
      expect(_codes(noIos.issues), contains('firebase_ios_file_missing'));
    });
  });
}
