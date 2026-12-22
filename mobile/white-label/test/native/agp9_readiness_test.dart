import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// OI-061 / D-037 step one: the build logic must not depend on an AGP
/// implementation class that AGP 9 no longer hands out.
///
/// What this is about. Every Flutter plugin module is an Android *library*, and
/// most of them still declare Java 8 or 11. This project compiles at 21, so the
/// build forces source/target compatibility and Kotlin's `jvmTarget` onto every
/// subproject. It did that by casting each module's `android` extension to
/// `com.android.build.gradle.BaseExtension` — an implementation class. Under
/// AGP 9's new DSL the object is an `ApplicationExtensionImpl$AgpDecorated`,
/// and AGP documents the result as
/// `ClassCastException: … cannot be cast to com.android.build.gradle.BaseExtension`.
/// So the cast is the single thing standing between this project and AGP 9,
/// and it is replaced here by the **public** DSL interfaces, which both the old
/// and the new DSL implement.
///
/// The Java level itself is not being changed: the point of the exercise is
/// that the build keeps doing exactly what it did.
void main() {
  final settingsFile = File('android/settings.gradle.kts').readAsStringSync();

  /// The build logic without its comments: a comment may *name* the class the
  /// code must not use, which is exactly what the one above the block does.
  final settings = settingsFile
      .split('\n')
      .where((l) => !l.trimLeft().startsWith('//'))
      .join('\n');
  final root = File('android/build.gradle.kts').readAsStringSync();
  final properties = File('android/gradle.properties').readAsStringSync();

  group('the AGP coupling', () {
    test('no longer names an AGP implementation class', () {
      expect(
          settings, isNot(contains('com.android.build.gradle.BaseExtension')),
          reason: 'AGP 9 cannot cast its extension to this class; it is the '
              'documented ClassCastException');
      // The whole `com.android.build.gradle` package is implementation; the
      // public DSL lives under `com.android.build.api.dsl`.
      expect(settings, isNot(contains('com.android.build.gradle.')),
          reason: 'nothing in the build logic should reach into AGP internals');
    });

    test('uses the public DSL interfaces instead', () {
      expect(
          settings, contains('com.android.build.api.dsl.ApplicationExtension'));
      expect(settings, contains('com.android.build.api.dsl.LibraryExtension'));
    });

    test('still forces Java 21 on every module, which is the whole point', () {
      // In settings.gradle.kts, through the extension…
      expect(settings, contains('JavaVersion.VERSION_21'));
      expect(settings, contains('JvmTarget.JVM_21'));
      // …and in the root build file, at task level, which is what reaches
      // javac and kotlinc. Both halves existed before this change and both
      // stay, so the behaviour is unchanged.
      expect(root, contains('sourceCompatibility = "21"'));
      expect(root, contains('targetCompatibility = "21"'));
      expect(root, contains('JvmTarget.JVM_21'));
    });
  });

  group('the AGP 9 opt-out that has to stay', () {
    test('android.newDsl is still false, and says why', () {
      expect(properties, contains('android.newDsl=false'),
          reason: 'AGP documents the Kotlin Android plugin as incompatible '
              'with the new DSL, and this project applies it');
      // A flag nobody can explain is a flag somebody deletes. The reason lives
      // next to it so the next person can judge when it may go (AGP 10 removes
      // the opt-out, which is the real deadline — see D-037).
      final line = properties
          .split('\n')
          .indexWhere((l) => l.trim().startsWith('android.newDsl'));
      expect(line, greaterThan(0));
      final before = properties.split('\n').sublist(0, line).join('\n');
      expect(before, contains('newDsl'),
          reason: 'the comment above the flag must mention it by name');
    });
  });
}
