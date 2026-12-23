import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// OI-064: the Gradle half of the dependency surface, which the pub licence
/// inventory says of itself it cannot see.
///
/// Two things are pinned here, and both would otherwise drift silently.
///
/// 1. **The Facebook SDK version.** `facebook_app_events` declares the open
///    range `[18.0,19.0)`, so two merchants building the same generated source
///    on different days could ship different native code — in a pipeline where
///    every merchant publishes their own binary, that is the one kind of
///    difference nobody can explain afterwards. `android/build.gradle.kts`
///    forces the version this project has built and verified against, and
///    Gradle's own `dependencyInsight` reports it as *"Selected by rule"*.
/// 2. **The evidence file and the generated page.** The audit of what the app
///    actually ships is rendered from `docs/legal/native-dependencies.json`;
///    if the pin and the evidence disagreed, the page would describe a build
///    nobody makes.
void main() {
  final gradle = File('android/build.gradle.kts');
  final evidenceFile = File('docs/legal/native-dependencies.json');
  final doc = File('docs/legal/NATIVE-DEPENDENCIES.md');

  late Map<String, dynamic> evidence;
  late List<Map<String, dynamic>> artifacts;

  setUpAll(() {
    evidence =
        jsonDecode(evidenceFile.readAsStringSync()) as Map<String, dynamic>;
    artifacts = (evidence['artifacts'] as List).cast<Map<String, dynamic>>();
  });

  String? versionOf(String coordinatePrefix) {
    for (final a in artifacts) {
      if ((a['coordinate'] as String).startsWith('$coordinatePrefix:')) {
        return a['version'] as String;
      }
    }
    return null;
  }

  group('the Facebook SDK is pinned, not ranged', () {
    test('the build file forces one version, with a reason', () {
      final text = gradle.readAsStringSync();
      expect(text, contains('com.facebook.android'));
      expect(text, contains('facebook-android-sdk'));
      expect(text, contains('useVersion(pinnedFacebookAndroidSdk)'));
      expect(text, contains('because('),
          reason: 'Gradle prints this reason in dependencyInsight; a forced '
              'version with no reason is a mystery to the next reader');
    });

    test('the pinned version is the one the audit recorded', () {
      final pin = RegExp(r'val pinnedFacebookAndroidSdk = "([0-9][^"]*)"')
          .firstMatch(gradle.readAsStringSync());
      expect(pin, isNotNull, reason: 'the pin must be one named constant');
      final audited = versionOf('com.facebook.android:facebook-android-sdk');
      expect(audited, isNotNull,
          reason: 'the SDK must appear in the native dependency evidence');
      expect(pin!.group(1), audited,
          reason: 'the build pins ${pin.group(1)} but the evidence describes '
              '$audited: one of the two is lying about what ships');
    });

    test('the pin is a real version, not a range or a plus', () {
      final pin = RegExp(r'val pinnedFacebookAndroidSdk = "([^"]*)"')
          .firstMatch(gradle.readAsStringSync())!
          .group(1)!;
      expect(pin, matches(RegExp(r'^\d+\.\d+\.\d+$')));
      expect(pin, isNot(contains('+')));
      expect(pin, isNot(contains('[')));
    });
  });

  group('the native dependency evidence', () {
    test('covers what ships and says what it does not cover', () {
      expect(artifacts, isNotEmpty);
      final notCovered = (evidence['not_covered'] as List).join(' ');
      expect(notCovered, contains('CocoaPods'),
          reason: 'the Apple side is absent, and absence has to be stated');
      expect(evidence['verified_from'].toString(), contains('digest'),
          reason: 'a coordinate is not an artifact');
    });

    test('every artifact carries a digest and a size', () {
      for (final a in artifacts) {
        expect((a['sha256'] as String).length, 64,
            reason: '${a['coordinate']}');
        expect(a['bytes'], isA<int>());
        expect(a['bytes'], greaterThan(0));
      }
    });

    test('the artifacts that ship .so files name their ABIs', () {
      final withNative =
          artifacts.where((a) => (a['native_libraries'] as List).isNotEmpty);
      expect(withNative, isNotEmpty,
          reason: 'this app does link prebuilt native libraries; an audit that '
              'found none would be measuring the wrong thing');
      for (final a in withNative) {
        for (final lib in (a['native_libraries'] as List).cast<Map>()) {
          expect(lib['abi'], isNot('?'),
              reason: '${a['coordinate']} ${lib['path']}');
          expect(lib['bytes'], greaterThan(0));
        }
      }
    });

    test('the NOTICE texts are captured, not summarised', () {
      final notices = <String>[];
      for (final a in artifacts) {
        for (final n in (a['notice_files'] as List).cast<Map>()) {
          if (n.containsKey('text')) notices.add(n['text'] as String);
        }
      }
      expect(notices, isNotEmpty,
          reason: 'at least Apache Tika ships one, and Apache-2.0 §4(d) makes '
              'it a redistribution obligation');
      expect(notices.join('\n'), contains('Apache Tika core'));
    });

    test('the generated page is current', () {
      expect(doc.existsSync(), isTrue);
      final run = Process.runSync(
          'python3', ['-I', 'tool/native_dependency_inventory.py']);
      expect(run.exitCode, 0,
          reason: 'the page is stale; regenerate it with --write\n'
              '${run.stdout}${run.stderr}');
    });
  });
}
