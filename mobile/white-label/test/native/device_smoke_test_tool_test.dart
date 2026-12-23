import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// The device pass is the one verification this project has never been able to
/// do, and four recorded decisions wait on it (D-021, D-035, D-036) plus the
/// transport issue OI-004. Two things are pinned here.
///
/// 1. The checklist cannot quietly lose a blocker. If someone trims the
///    document, the ID they drop fails this test, because the whole point of
///    the document is that those items get answered on a phone.
/// 2. The helper script stays a *collector*. It installs a build and gathers
///    logs and screenshots for a human to judge; it must never wipe a device,
///    uninstall anything, take root, or weaken the device's verification — a
///    tester runs it on their own phone.
void main() {
  final doc = File('docs/project/DEVICE-SMOKE-TEST.md');
  final script = File('tool/device_smoke_test.sh');

  group('the checklist', () {
    test('still names every decision and issue that waits on a device', () {
      final text = doc.readAsStringSync();
      for (final id in const [
        'D-021', // PDF preview parity
        'D-035', // adaptive launcher icons
        'D-036', // release shrinking
        'OI-004', // cleartext and the TLS bypass
        'OI-029', // shrinking issue
        'SEC-6', // session teardown
      ]) {
        expect(text, contains(id), reason: '$id has nobody else to verify it');
      }
    });

    test('says plainly that it has never been run', () {
      final text = doc.readAsStringSync().toLowerCase();
      expect(text, contains('never executed'),
          reason: 'a procedure document that reads as a result is the exact '
              'dishonesty this project forbids');
    });
  });

  group('the collector script', () {
    test('exists and is executable', () {
      expect(script.existsSync(), isTrue);
      // The mode bits matter: the document tells a tester to run it directly.
      final mode = script.statSync().mode & 0x1ff;
      expect(mode & 0x40, 0x40, reason: 'owner execute bit is not set');
    });

    test('installs a build and collects, but never changes the device', () {
      final text = script.readAsStringSync();
      expect(text, contains('adb install'));
      expect(text, contains('logcat'));
      expect(text, contains('screencap'));
      for (final destructive in const [
        'adb uninstall',
        'pm clear',
        'adb root',
        'disable-verity',
        'adb shell rm',
        'adb reboot',
        'wipe',
        'format',
      ]) {
        expect(text, isNot(contains(destructive)),
            reason: 'a tester runs this on their own phone: $destructive is '
                'not this script\'s business');
      }
    });

    test('treats the captured log as sensitive instead of printing it', () {
      final text = script.readAsStringSync();
      // The log of a real session can contain a token, an OTP or a phone
      // number. The script must say so and must not cat the file.
      expect(text.toLowerCase(), contains('review'));
      expect(text, isNot(contains('cat "\$LOG"')));
      expect(text, isNot(contains('cat \$LOG')));
    });

    test('refuses to run without the arguments it needs', () {
      // Running it with no arguments must print usage and fail, not start
      // guessing which device or which APK was meant.
      final text = script.readAsStringSync();
      expect(text, contains('usage'));
      expect(text, contains('set -'),
          reason: 'strict mode, or a failed step '
              'is silently skipped and the report looks complete');
    });
  });
}
