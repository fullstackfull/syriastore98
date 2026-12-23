import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// OI-029: Android release shrinking (R8 + resource shrinking).
///
/// Two things are being pinned here, and the second is the important one.
///
/// 1. The configuration exists and is **opt-in**, not on by default. R8 renames
///    and removes code, which changes runtime behaviour in ways only a device
///    can confirm; this project has never run on one. Shipping merchants a
///    shrunk release that nobody started would be claiming a verification that
///    does not exist, so the switch is off until a device smoke test passes.
/// 2. The keep rules are **justified by evidence**, not copied. A rule is in the
///    file only because the library that needs it ships no consumer rules of
///    its own — which was checked against the resolved release classpath, not
///    assumed.
void main() {
  final gradle = File('android/app/build.gradle.kts').readAsStringSync();
  final rules = File('android/app/proguard-rules.pro');

  group('the switch', () {
    test('release shrinking is configured at all', () {
      expect(gradle, contains('isMinifyEnabled'),
          reason: 'without this the release variant ships unshrunk, which is '
              'what OI-029 is about');
      expect(gradle, contains('isShrinkResources'));
      expect(gradle, contains('proguard-rules.pro'),
          reason: 'the keep rules have to be wired into the release variant, '
              'or R8 would run without them');
    });

    test('it is off unless a build asks for it', () {
      // The property and the environment variable are the two ways CI or a
      // workstation can turn it on; neither may be the default.
      expect(gradle, contains('enableShrinking'));
      expect(gradle, contains('ENABLE_SHRINKING'));
      expect(gradle, isNot(contains('isMinifyEnabled = true')),
          reason: 'a hard-coded true would ship an unverified R8 build to '
              'every merchant');
    });

    test('the reason it is off is written where it is read', () {
      final block = gradle.substring(gradle.indexOf('isMinifyEnabled') - 1600,
          gradle.indexOf('isMinifyEnabled'));
      expect(block.toLowerCase(), contains('device'),
          reason: 'the next person must see why the default is off, next to '
              'the default');
      expect(block, contains('OI-029'));
    });
  });

  group('the keep rules', () {
    test('exist and keep the PDFium JNI surface', () {
      expect(rules.existsSync(), isTrue);
      final text = rules.readAsStringSync();
      // VERIFIED from the resolved release classpath: PdfiumAndroid-1.9.8.aar
      // ships NO consumer ProGuard rules, and com.shockwave.pdfium.PdfiumCore
      // declares 26 native methods while the native side constructs
      // PdfDocument, its Bookmark/Link/Meta inner classes and util.Size(F).
      // Renaming any of them breaks PDF preview at runtime, silently.
      expect(text, contains('com.shockwave.pdfium'));
      expect(text, contains('native <methods>'),
          reason: 'every plugin with JNI needs its native method names kept');
    });

    test('say why each rule is there', () {
      final text = rules.readAsStringSync();
      final keeps =
          RegExp(r'^\s*-keep', multiLine: true).allMatches(text).length;
      expect(keeps, greaterThan(0));
      // A rule without a reason is a rule nobody can remove later.
      final comments =
          RegExp(r'^\s*#', multiLine: true).allMatches(text).length;
      expect(comments, greaterThanOrEqualTo(keeps),
          reason: 'each keep rule carries at least one comment line of '
              'justification');
    });

    test('keep nothing the dependency already keeps for itself', () {
      final text = rules.readAsStringSync();
      // These ship consumer rules on the resolved release classpath (gson
      // 2.13.2 carries META-INF/proguard/gson.pro; the Firebase and Facebook
      // AARs carry their own), so repeating them here would be noise that
      // outlives the reason for it.
      for (final already in const [
        'com.google.gson',
        'com.facebook',
        'com.google.firebase',
      ]) {
        expect(text, isNot(contains('-keep class $already')),
            reason: '$already ships its own consumer rules');
      }
    });
  });
}
