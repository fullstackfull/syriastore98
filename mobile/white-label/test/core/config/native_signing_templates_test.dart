import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/publishing_identity.dart';

/// The signing templates carry names and placeholders, never values (D-020,
/// PUB-2). They are only useful if they agree with the code that consumes them.
void main() {
  group('android/key.properties.example', () {
    final lines = File('android/key.properties.example')
        .readAsLinesSync()
        .where((l) => l.trim().isNotEmpty && !l.trimLeft().startsWith('#'))
        .toList();

    test('names exactly the keys the Gradle release-signing guard requires',
        () {
      final gradle = File('android/app/build.gradle.kts').readAsStringSync();
      final required = RegExp(r'val missingKeystoreKeys = listOf\(([^)]*)\)')
          .firstMatch(gradle)!
          .group(1)!
          .split(',')
          .map((s) => s.trim().replaceAll('"', ''))
          .toList();
      expect(required, isNotEmpty);
      expect(lines.map((l) => l.split('=').first).toList(), required);
    });

    test('holds no value at all', () {
      for (final line in lines) {
        expect(line.split('=').skip(1).join('='), isEmpty, reason: line);
      }
    });

    test('the filled-in file is ignored and the example is not', () {
      final ignore = File('.gitignore').readAsStringSync().split('\n');
      expect(ignore, contains('**/android/key.properties'));

      // 0 = ignored, 1 = not ignored; 128 (not a repository) or a missing git
      // executable means git cannot answer here, and the .gitignore line above
      // is then all that can be checked.
      int? ignored(String path) {
        try {
          final code =
              Process.runSync('git', ['check-ignore', '-q', path]).exitCode;
          return code == 0 || code == 1 ? code : null;
        } on ProcessException {
          return null;
        }
      }

      final filledIn = ignored('android/key.properties');
      if (filledIn != null) {
        expect(filledIn, 0, reason: 'android/key.properties must be ignored');
        expect(ignored('android/key.properties.example'), 1,
            reason: 'android/key.properties.example must not be ignored');
      }
    });
  });

  group('ios/ExportOptions.plist.template', () {
    final text = File('ios/ExportOptions.plist.template').readAsStringSync();

    test('has exactly the three documented placeholders', () {
      final found = RegExp(r'__[A-Z_]+__').allMatches(text).map((m) => m[0]!);
      expect(found.toSet(), {
        '__APPLE_TEAM_ID__',
        '__IOS_BUNDLE_ID__',
        '__PROVISIONING_PROFILE_NAME__',
      });
    });

    test('is a plist that exports and does not upload, and embeds no files',
        () {
      expect(text, startsWith('<?xml'));
      expect(text, contains('<plist version="1.0">'));
      expect(
          text, contains('<key>destination</key>\n  <string>export</string>'));
      expect(text, isNot(contains('<data>')));
      expect(text, isNot(contains('<key>appleId')));
      expect(text.toLowerCase(), isNot(contains('password</key>')));
    });

    test('its placeholders can never pass the publishing-identity checks', () {
      String doc(String team, String profile) => '{"ios": {'
          '"team_id": "$team", "provisioning_profile_name": "$profile",'
          '"push_environment": "production"}}';
      final r = checkPublishingIdentity(
        doc('__APPLE_TEAM_ID__', '__PROVISIONING_PROFILE_NAME__'),
        androidApplicationId: 'com.acme.shop',
        iosBundleId: 'com.acme.shop',
        release: true,
      );
      expect(r.issues.where((i) => i.code == 'publishing_placeholder'),
          hasLength(2));
    });
  });
}
