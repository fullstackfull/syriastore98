import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

import 'real_template.dart';
import 'synthetic_merchants.dart';

/// `BUILD-INSTRUCTIONS.md` is the only page a merchant reads before their first
/// build, and it is generated — so a wrong version in it is wrong in every
/// export at once, and the merchant meets it as a Gradle error with no obvious
/// cause.
///
/// The Java version is the one that bites. The template's Android build
/// compiles against a fixed `JavaVersion`/`jvmTarget`, and Gradle cannot target
/// a release newer than the JDK running it: a merchant on an older JDK than the
/// build asks for fails at `compileDebugJavaWithJavac`, not at a version check.
/// So the instructions must name the version the build actually requires, read
/// from the build files rather than typed twice.
void main() {
  /// The Java release the generated Android project compiles against, as the
  /// Gradle files themselves state it. `android/app/build.gradle.kts` uses the
  /// `JavaVersion.VERSION_nn` enum, `android/build.gradle.kts` the plain
  /// string and the Kotlin `JVM_nn` target; all of them must agree, because a
  /// merchant installs one JDK.
  Set<String> javaReleasesInGradle() {
    final app = File('android/app/build.gradle.kts').readAsStringSync();
    final root = File('android/build.gradle.kts').readAsStringSync();
    return <String>{
      for (final m in RegExp(
              r'(?:source|target)Compatibility\s*=\s*JavaVersion\.VERSION_(\d+)')
          .allMatches(app))
        m.group(1)!,
      for (final m in RegExp(r'(?:source|target)Compatibility\s*=\s*"(\d+)"')
          .allMatches(root))
        m.group(1)!,
      for (final m in RegExp(r'JvmTarget\.JVM_(\d+)').allMatches(root))
        m.group(1)!,
    };
  }

  test('the Android build asks for exactly one Java release', () {
    final releases = javaReleasesInGradle();
    expect(releases, isNotEmpty,
        reason: 'this test reads the requirement from the build files; if the '
            'pattern no longer matches, the test is blind, not passing');
    expect(releases.length, 1,
        reason: 'the Gradle files disagree about the Java release ($releases); '
            'a merchant installs one JDK');
  });

  test('the template descriptor records that same Java release', () {
    final jdk = realDescriptor.toolchain['jdk'];
    expect(jdk, isNotNull,
        reason: 'the toolchain block is what the generated instructions are '
            'written from; a JDK typed into the generator instead can drift '
            'from the build files without anything failing');
    expect(jdk, javaReleasesInGradle().single);
  });

  test('the generated instructions name the JDK the build requires', () {
    final required = javaReleasesInGradle().single;
    for (final merchant in <SyntheticMerchant>[
      acmeMerchant(),
      bravoMerchant()
    ]) {
      final r = generateReal(merchant);
      expect(r.tree, isNotNull, reason: r.issues.join('\n'));
      final text = r.tree!.text('BUILD-INSTRUCTIONS.md')!;

      expect(text, contains('JDK $required'),
          reason: 'the instructions must name JDK $required, which is what '
              'android/ compiles against');
      // And no *other* JDK number, which is the failure this test exists for:
      // a stale literal that still reads plausibly.
      final named =
          RegExp(r'JDK (\d+)').allMatches(text).map((m) => m.group(1)!).toSet();
      expect(named, <String>{required},
          reason: 'the instructions name JDK $named; a merchant who installs '
              'the wrong one fails in javac with no hint why');
    }
  });

  test(
      'the instructions name the Flutter and Dart versions from the descriptor',
      () {
    final r = generateReal(acmeMerchant());
    final text = r.tree!.text('BUILD-INSTRUCTIONS.md')!;
    expect(text, contains('Flutter ${realDescriptor.toolchain['flutter']}'));
    expect(text, contains('Dart ${realDescriptor.toolchain['dart']}'));
  });
}
