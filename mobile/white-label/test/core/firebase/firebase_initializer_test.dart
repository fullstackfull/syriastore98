import 'package:firebase_core/firebase_core.dart' show FirebaseOptions;
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/firebase/firebase_initializer.dart';

const _options = FirebaseOptions(
  apiKey: 'AIzaSyFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKE0',
  appId: '1:482915037264:android:a1b2c3d4e5f60718',
  messagingSenderId: '482915037264',
  projectId: 'acme-shop-1a2b3',
);

/// Scripted stand-in for the FlutterFire plugin.
class _Gateway implements FirebaseGateway {
  _Gateway({
    this.alreadyInitialized = false,
    this.initializeResult,
    this.initializeError,
    this.nativeResult,
    this.nativeError,
  });

  @override
  final bool alreadyInitialized;
  final FirebaseAppInfo? initializeResult;
  final FirebaseInitFailure? initializeError;
  final FirebaseAppInfo? nativeResult;
  final FirebaseInitFailure? nativeError;

  final calls = <String>[];

  @override
  Future<FirebaseAppInfo> initializeWithOptions(FirebaseOptions options) async {
    calls.add('initialize(${options.projectId})');
    if (initializeError != null) throw initializeError!;
    return initializeResult!;
  }

  @override
  Future<FirebaseAppInfo> useNativeDefault() async {
    calls.add('native');
    if (nativeError != null) throw nativeError!;
    return nativeResult!;
  }
}

const _mine = FirebaseAppInfo(name: '[DEFAULT]', projectId: 'acme-shop-1a2b3');
const _other =
    FirebaseAppInfo(name: '[DEFAULT]', projectId: 'rival-shop-4d5e6');

void main() {
  test('no native app: it initialises with the build options', () async {
    final g = _Gateway(initializeResult: _mine);
    final r = await initializeFirebase(g,
        options: _options, expectedProjectId: 'acme-shop-1a2b3');
    expect(r.status, FirebaseInitStatus.initialized);
    expect(r.projectMatches, isTrue);
    expect(g.calls, ['initialize(acme-shop-1a2b3)']);
  });

  test('a native-configured default app (duplicate-app) is used, not a crash',
      () async {
    final g = _Gateway(
      initializeError: const FirebaseInitFailure('duplicate-app'),
      nativeResult: _mine,
    );
    final r = await initializeFirebase(g,
        options: _options, expectedProjectId: 'acme-shop-1a2b3');
    expect(r.status, FirebaseInitStatus.usedNativeApp);
    expect(r.projectMatches, isTrue);
    expect(g.calls, ['initialize(acme-shop-1a2b3)', 'native']);
  });

  test(
      'an app that is already initialised is reused without initialising again',
      () async {
    final g = _Gateway(alreadyInitialized: true, nativeResult: _mine);
    final r = await initializeFirebase(g,
        options: _options, expectedProjectId: 'acme-shop-1a2b3');
    expect(r.status, FirebaseInitStatus.usedNativeApp);
    expect(g.calls, ['native']);
  });

  test('another merchant\'s native project is reported, still not a crash',
      () async {
    final g = _Gateway(
      initializeError: const FirebaseInitFailure('duplicate-app'),
      nativeResult: _other,
    );
    final r = await initializeFirebase(g,
        options: _options, expectedProjectId: 'acme-shop-1a2b3');
    expect(r.status, FirebaseInitStatus.usedNativeApp);
    expect(r.projectMatches, isFalse);
    // Project ids are masked in logs (first four characters).
    expect(r.message, contains('riva…'));
    expect(r.message, contains('acme…'));
    expect(r.message, isNot(contains('rival-shop-4d5e6')));
  });

  test('a project mismatch after a fresh initialisation is reported too',
      () async {
    final g = _Gateway(initializeResult: _other);
    final r = await initializeFirebase(g,
        options: _options, expectedProjectId: 'acme-shop-1a2b3');
    expect(r.status, FirebaseInitStatus.initialized);
    expect(r.projectMatches, isFalse);
  });

  test('any other failure is returned, never thrown', () async {
    for (final code in ['invalid-api-key', 'network-request-failed', 'x']) {
      final g = _Gateway(
          initializeError: FirebaseInitFailure(code),
          nativeError: const FirebaseInitFailure('no-app'));
      final r = await initializeFirebase(g,
          options: _options, expectedProjectId: 'acme-shop-1a2b3');
      expect(r.status, FirebaseInitStatus.failed, reason: code);
      expect(r.message, contains(code));
    }
  });

  test('unexpected errors are contained too', () async {
    final g = _ThrowingGateway();
    final r = await initializeFirebase(g,
        options: _options, expectedProjectId: 'acme-shop-1a2b3');
    expect(r.status, FirebaseInitStatus.failed);
  });

  test(
      'without options (an unsupported platform) the native app is the only chance',
      () async {
    final g = _Gateway(nativeResult: _mine);
    final r = await initializeFirebase(g,
        options: null, expectedProjectId: 'acme-shop-1a2b3');
    expect(r.status, FirebaseInitStatus.usedNativeApp);
    expect(g.calls, ['native']);
  });

  test('no expected project configured: no comparison is made', () async {
    final g = _Gateway(initializeResult: _other);
    final r =
        await initializeFirebase(g, options: _options, expectedProjectId: '');
    expect(r.projectMatches, isTrue);
  });
}

class _ThrowingGateway implements FirebaseGateway {
  @override
  bool get alreadyInitialized => throw StateError('boom');

  @override
  Future<FirebaseAppInfo> initializeWithOptions(FirebaseOptions options) =>
      throw StateError('boom');

  @override
  Future<FirebaseAppInfo> useNativeDefault() => throw StateError('boom');
}
