import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/core/firebase/firebase_build_defines.dart';
import 'package:syriapharmacy/firebase_options.dart';

/// D-023: the reusable core has no Firebase project of its own. Without the
/// `FIREBASE_*` defines the options are absent (the explicit "unconfigured"
/// state), never another project's.
void main() {
  test('no Firebase identifier is compiled in by default', () {
    expect(BuildDefines.firebaseProjectId, isEmpty);
    expect(FirebaseBuildDefines.messagingSenderId, isEmpty);
    expect(FirebaseBuildDefines.storageBucket, isEmpty);
    for (final value in [
      FirebaseBuildDefines.androidApiKey,
      FirebaseBuildDefines.androidAppId,
      FirebaseBuildDefines.androidClientId,
      FirebaseBuildDefines.iosApiKey,
      FirebaseBuildDefines.iosAppId,
      FirebaseBuildDefines.iosClientId,
    ]) {
      expect(value, isEmpty);
    }
  });

  test('without defines there are no options for any platform', () {
    expect(DefaultFirebaseOptions.android, isNull);
    expect(DefaultFirebaseOptions.ios, isNull);
    expect(DefaultFirebaseOptions.currentPlatformOrNull, isNull);
    expect(() => DefaultFirebaseOptions.currentPlatform,
        throwsA(isA<UnsupportedError>()));
  });

  test('the sources hold no Firebase-looking literal', () {
    final files = [
      File('lib/firebase_options.dart'),
      File('lib/core/firebase/firebase_build_defines.dart'),
    ];
    final looksLikeFirebase = RegExp(
        r"""['"][^'"]*(AIza[0-9A-Za-z_-]{20,}|\d{9,}|:android:|:ios:|googleusercontent|firebasestorage|firebaseapp)[^'"]*['"]""");
    for (final file in files) {
      final code = file
          .readAsStringSync()
          .split('\n')
          .where((l) => !l.trimLeft().startsWith('//'))
          .join('\n');
      expect(looksLikeFirebase.hasMatch(code), isFalse, reason: file.path);
    }
  });
}
