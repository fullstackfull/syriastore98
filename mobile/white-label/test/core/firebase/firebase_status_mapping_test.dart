import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/firebase/firebase_initializer.dart';
import 'package:syriapharmacy/core/firebase/firebase_runtime.dart';

FirebaseInitResult _result(FirebaseInitStatus status, {bool matches = true}) =>
    FirebaseInitResult(status: status, projectMatches: matches, message: 'x');

void main() {
  test('an app of the configured project is ready', () {
    for (final status in [
      FirebaseInitStatus.initialized,
      FirebaseInitStatus.usedNativeApp,
    ]) {
      expect(firebaseStatusFor(_result(status), hadOptions: true),
          FirebaseStatus.ready);
      expect(firebaseStatusFor(_result(status), hadOptions: false),
          FirebaseStatus.ready);
    }
  });

  test('an app of ANOTHER project is never ready (D-019, D-023)', () {
    expect(
        firebaseStatusFor(
            _result(FirebaseInitStatus.usedNativeApp, matches: false),
            hadOptions: true),
        FirebaseStatus.failed);
  });

  test('no options and no native app is the explicit unconfigured state', () {
    expect(
        firebaseStatusFor(_result(FirebaseInitStatus.failed, matches: false),
            hadOptions: false),
        FirebaseStatus.unconfigured);
  });

  test('configured but failing to start is failed, not unconfigured', () {
    expect(
        firebaseStatusFor(_result(FirebaseInitStatus.failed, matches: false),
            hadOptions: true),
        FirebaseStatus.failed);
  });
}
