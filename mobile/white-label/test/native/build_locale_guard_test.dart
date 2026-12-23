import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// The Android build refuses a machine whose locale cannot read the app's own
/// asset names, and says what to do about it.
///
/// Why this exists: the pharmacy health module ships category images whose file
/// names are Arabic. Gradle decodes file names with the JVM's
/// `sun.jnu.encoding`, which follows the **operating system locale** and is
/// ignored when passed as `-Dsun.jnu.encoding`. On a machine with no locale —
/// a plain container image, several CI images, this development container —
/// it is ASCII, those assets become unreadable, and the build dies inside
/// `:app:compileFlutterBuildDebug` with `Could not stat file`, which names
/// neither the cause nor the cure. VERIFIED on the first real Android build of
/// this project (2026-10-28).
void main() {
  final root = File('android/build.gradle.kts');

  test('the root Gradle build proves it can read the bundle before building',
      () {
    final source = root.readAsStringSync();
    expect(source, contains('firstOrNull { !it.exists() }'),
        reason: 'the guard asks the only question that matters — can this '
            'machine see the files the app ships?');
    // The mistake worth pinning: a name the machine cannot decode fails every
    // stat, so `isFile` is false for exactly the entries worth catching. A
    // filter on it makes the guard silently pass on a broken machine, which is
    // how the first version of this guard failed its own verification.
    expect(source.contains('filter { it.isFile }'), isFalse,
        reason: 'filtering by isFile hides the undecodable entries');
    expect(source, contains('GradleException'),
        reason: 'it must fail the build, not warn: every later failure would '
            'be a confusing one');
    expect(source, contains('LANG'),
        reason: 'the message has to name the environment variable to set, '
            'because -Dsun.jnu.encoding does not work');
    expect(source, contains('--stop'),
        reason: 'a daemon started with the old locale serves the next build '
            'too, so the message has to say to stop it');
  });

  test('the guard judges the machine, not the name of its locale', () {
    final source = root.readAsStringSync();
    // Two machines this must NOT refuse: one whose locale is spelled
    // differently (en_US.utf8), and one whose launcher has no locale while the
    // daemon that does the file reading has one. Both read the bundle, so a
    // test on the locale's name would be wrong where a capability test is not.
    expect(source.contains('startsWith("utf")'), isFalse,
        reason: 'a test on the locale name refuses machines that work');
    expect(source.contains('== "UTF-8"'), isFalse,
        reason: 'an equality test would reject en_US.utf8');
    // The encoding still belongs in the message, as the likely cause.
    expect(source, contains('sun.jnu.encoding'));
  });

  test('the template itself no longer carries such a name (D-044)', () {
    // Until the health tools were retired, 20 Arabic-named category images
    // made this guard load-bearing for the template's own build. They are
    // gone. The guard stays anyway, and not out of sentiment: a merchant's
    // asset bundle is copied into their export as supplied, and an Arabic
    // file name there is entirely ordinary. The guard is therefore about the
    // merchant's build now rather than ours — so this test records the
    // template's state instead of asserting the opposite of it.
    final offenders = <String>[];
    for (final entity in Directory('assets').listSync(recursive: true)) {
      final name = entity.uri.pathSegments.where((s) => s.isNotEmpty).last;
      if (name.runes.any((r) => r > 127)) offenders.add(name);
    }
    expect(offenders, isEmpty,
        reason: 'a non-ASCII name is allowed back, but it makes the guard '
            'load-bearing for the template too: say so in the asset inventory '
            'and in docs/project/ENGINEERING-BASELINE.md');
  });

  test('our own Android jobs set a UTF-8 locale, so they never trip it', () {
    for (final path in const [
      '.github/workflows/android-build.yml',
      '.github/workflows/merchant-export-build.yml',
    ]) {
      final workflow = File(path).readAsStringSync();
      expect(workflow, contains('LANG: C.UTF-8'), reason: path);
    }
  });
}
