/// Whether this build can talk to Firebase right now (owner decision D-023).
///
/// The reusable core ships with no Firebase project. A build without the
/// merchant's `FIREBASE_*` values is in the explicit [FirebaseStatus.unconfigured]
/// state and every Firebase-dependent flow (push token and topics, phone OTP)
/// is guarded on [FirebaseRuntime.isReady] instead of throwing `no-app`.
///
/// Pure Dart (no firebase_core import), set once at startup by `main()` from the
/// result of `initializeFirebase`.
enum FirebaseStatus {
  /// Startup has not decided yet (also the state in unit tests).
  pending,

  /// No Firebase configuration in this build and no native default app.
  unconfigured,

  /// A default app exists and belongs to the configured project.
  ready,

  /// Configured, but initialisation failed or the app belongs to another
  /// project than this build is configured for; Firebase flows stay off.
  failed,
}

abstract final class FirebaseRuntime {
  static FirebaseStatus _status = FirebaseStatus.pending;

  static FirebaseStatus get status => _status;
  static bool get isReady => _status == FirebaseStatus.ready;

  static void update(FirebaseStatus status) => _status = status;

  /// Back to [FirebaseStatus.pending] (tests).
  static void reset() => _status = FirebaseStatus.pending;
}
