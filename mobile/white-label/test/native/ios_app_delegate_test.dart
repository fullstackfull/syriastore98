import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// Source guards for `ios/Runner/AppDelegate.swift` (template contract,
/// section 5). The template ships no GoogleService-Info.plist, no Maps key and
/// no Facebook app id, so each SDK is started only when its configuration is
/// present, and no identifier is written into Swift.
///
/// Text-level: these prove what the file says, not that it compiles or that
/// the SDKs behave (no Swift toolchain or macOS here).
void main() {
  final raw = File('ios/Runner/AppDelegate.swift').readAsStringSync();

  // Code without comments, so a guard mentioned in a comment does not count.
  final code = raw
      .replaceAll(RegExp(r'/\*[\s\S]*?\*/'), '')
      .replaceAll(RegExp(r'//[^\n]*'), '');

  String squash(String s) => s.replaceAll(RegExp(r'\s+'), ' ');

  test('FirebaseApp.configure() runs only when the plist is in the bundle', () {
    expect('FirebaseApp.configure()'.allMatches(code), hasLength(1));
    expect(
      squash(code),
      contains(squash('if Bundle.main.path(forResource: "GoogleService-Info", '
          'ofType: "plist") != nil { FirebaseApp.configure() }')),
    );
  });

  test('the Maps key comes from Info.plist; Swift holds no key', () {
    final calls = RegExp(r'GMSServices\.provideAPIKey\(([^)]*)\)')
        .allMatches(code)
        .toList();
    expect(calls, hasLength(1));
    expect(calls.single.group(1)!.trim(), isNot(startsWith('"')),
        reason: 'the argument must be a value, never a string literal');
    expect(code, contains('infoPlistString("GMSApiKey")'));
    // An unconfigured build still hands the SDK a key (it aborts the first time
    // a map is created without one), and that key is inert: `.invalid` never
    // resolves.
    expect(code, contains('?? "template.invalid"'));
    expect(raw, isNot(contains('YOUR_')));
    expect(raw, isNot(matches(RegExp(r'AIza[0-9A-Za-z_\-]{20,}'))));
  });

  test('the Facebook SDK is started only for a build with a Facebook app id',
      () {
    expect('ApplicationDelegate.shared.application('.allMatches(code),
        hasLength(1));
    expect(
      squash(code),
      contains('if infoPlistString("FacebookAppID") != nil { '
          'ApplicationDelegate.shared.application('),
    );
  });

  test('an empty or missing Info.plist value counts as not configured', () {
    // An undefined $(VARIABLE) expands to "" in a plist, never to "absent".
    final helper = RegExp(
            r'private func infoPlistString\(_ key: String\) -> String\? \{([\s\S]*?)\n\}')
        .firstMatch(code)!
        .group(1)!;
    expect(helper, contains('Bundle.main.object(forInfoDictionaryKey: key)'));
    expect(helper, contains('trimmingCharacters(in: .whitespacesAndNewlines)'));
    expect(helper, contains('isEmpty'));
    expect(helper, contains('nil'));
  });

  test('the only string literals are file, key and plugin names', () {
    final literals =
        RegExp(r'"([^"\\]*)"').allMatches(code).map((m) => m.group(1)!).toSet();
    expect(literals, {
      'GoogleService-Info',
      'plist',
      'FacebookAppID',
      'GMSApiKey',
      'template.invalid',
      'FlutterDownloaderPlugin',
    });
  });

  test('the SDK modules stay imported: linkage does not depend on the merchant',
      () {
    final imports = RegExp(r'^import (\w+)$', multiLine: true)
        .allMatches(code)
        .map((m) => m.group(1)!)
        .toList();
    expect(imports, [
      'UIKit',
      'Flutter',
      'Firebase',
      'GoogleMaps',
      'flutter_downloader',
      'FBSDKCoreKit',
      'FBSDKLoginKit',
    ]);
  });
}
