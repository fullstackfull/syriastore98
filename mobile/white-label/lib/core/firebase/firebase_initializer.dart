import 'package:firebase_core/firebase_core.dart';
import 'package:flutter/foundation.dart';

import 'firebase_runtime.dart';

/// The facts about a Firebase app that initialisation needs.
class FirebaseAppInfo {
  const FirebaseAppInfo({required this.name, required this.projectId});
  final String name;
  final String projectId;
}

/// A failure reported by the FlutterFire plugin, reduced to its code.
class FirebaseInitFailure implements Exception {
  const FirebaseInitFailure(this.code);
  final String code;
  @override
  String toString() => 'FirebaseInitFailure($code)';
}

/// The slice of the FlutterFire plugin that initialisation uses, so the
/// decisions below can be tested without a platform.
abstract interface class FirebaseGateway {
  /// Whether an app is already registered (a hot restart, a background
  /// isolate, or one the native layer configured).
  bool get alreadyInitialized;

  /// Initialises the default app with [options].
  /// Throws [FirebaseInitFailure] (`duplicate-app` when a native-configured
  /// default app exists).
  Future<FirebaseAppInfo> initializeWithOptions(FirebaseOptions options);

  /// The default app the native layer configured from the merchant's
  /// `google-services.json` / `GoogleService-Info.plist`.
  Future<FirebaseAppInfo> useNativeDefault();
}

enum FirebaseInitStatus {
  /// The Dart layer initialised the default app with the build options.
  initialized,

  /// A default app already existed (native configuration) and is used.
  usedNativeApp,

  /// No usable Firebase app; push, sign-in and analytics are unavailable.
  failed,
}

class FirebaseInitResult {
  const FirebaseInitResult({
    required this.status,
    required this.projectMatches,
    required this.message,
  });

  final FirebaseInitStatus status;

  /// False when the app in use belongs to another project than the one this
  /// build is configured for (D-019: a merchant's build must never run on
  /// another merchant's, or a retired, Firebase project).
  final bool projectMatches;

  /// Diagnostics with project ids masked; safe for logs.
  final String message;

  bool get ok => status != FirebaseInitStatus.failed;
}

/// What the rest of the app should believe about Firebase after [result]:
/// only an app of the configured project is [FirebaseStatus.ready]; a build
/// with no options and no native app is [FirebaseStatus.unconfigured] (the
/// explicit inert state of the reusable core); everything else is
/// [FirebaseStatus.failed]. Firebase-dependent flows run only when ready.
FirebaseStatus firebaseStatusFor(FirebaseInitResult result,
    {required bool hadOptions}) {
  if (result.ok) {
    return result.projectMatches ? FirebaseStatus.ready : FirebaseStatus.failed;
  }
  return hadOptions ? FirebaseStatus.failed : FirebaseStatus.unconfigured;
}

String _mask(String value) =>
    value.length <= 4 ? value : '${value.substring(0, 4)}…';

/// Initialises Firebase without ever aborting the app.
///
/// The old code called `Firebase.initializeApp(options: …)` unguarded. On a
/// platform whose native layer has already configured the default app from a
/// bundled client file (iOS `FirebaseApp.configure()`, the Android
/// google-services plugin) the plugin may answer `duplicate-app`, and any
/// failure stopped the whole launch (OI-001). Now the native app is used,
/// the project is compared with `expectedProjectId` (the merchant's
/// `FIREBASE_PROJECT_ID`), and the outcome is returned for diagnostics.
Future<FirebaseInitResult> initializeFirebase(
  FirebaseGateway gateway, {
  required FirebaseOptions? options,
  required String expectedProjectId,
}) async {
  FirebaseInitResult done(
      FirebaseInitStatus status, FirebaseAppInfo app, String how) {
    final matches =
        expectedProjectId.isEmpty || app.projectId == expectedProjectId;
    final message = matches
        ? 'firebase: $how (project ${_mask(app.projectId)})'
        : 'firebase: $how, but the app belongs to project ${_mask(app.projectId)} '
            'while this build is configured for ${_mask(expectedProjectId)}; '
            'check the merchant\'s google-services.json / GoogleService-Info.plist';
    debugPrint(message);
    return FirebaseInitResult(
        status: status, projectMatches: matches, message: message);
  }

  FirebaseInitResult failed(String reason) {
    final message = 'firebase: not initialised ($reason)';
    debugPrint(message);
    return FirebaseInitResult(
        status: FirebaseInitStatus.failed,
        projectMatches: false,
        message: message);
  }

  try {
    if (gateway.alreadyInitialized || options == null) {
      try {
        return done(FirebaseInitStatus.usedNativeApp,
            await gateway.useNativeDefault(), 'using the existing default app');
      } on FirebaseInitFailure catch (e) {
        return failed(options == null
            ? 'no options for this platform and no native app: ${e.code}'
            : e.code);
      }
    }

    try {
      return done(
          FirebaseInitStatus.initialized,
          await gateway.initializeWithOptions(options),
          'initialised from the build options');
    } on FirebaseInitFailure catch (first) {
      try {
        final native = await gateway.useNativeDefault();
        return done(FirebaseInitStatus.usedNativeApp, native,
            'using the native default app (${first.code})');
      } on FirebaseInitFailure {
        return failed(first.code);
      }
    }
  } catch (error) {
    // The type only: plugin errors can quote option values.
    return failed('unexpected ${error.runtimeType}');
  }
}

/// The real plugin behind [FirebaseGateway].
class FlutterFireGateway implements FirebaseGateway {
  const FlutterFireGateway();

  @override
  bool get alreadyInitialized => Firebase.apps.isNotEmpty;

  @override
  Future<FirebaseAppInfo> initializeWithOptions(FirebaseOptions options) async {
    try {
      return _info(await Firebase.initializeApp(options: options));
    } on FirebaseException catch (e) {
      throw FirebaseInitFailure(e.code);
    }
  }

  @override
  Future<FirebaseAppInfo> useNativeDefault() async {
    try {
      // Without options the plugin returns the default app that the native
      // layer configured from the bundled client file.
      return _info(await Firebase.initializeApp());
    } on FirebaseException catch (e) {
      throw FirebaseInitFailure(e.code);
    }
  }

  static FirebaseAppInfo _info(FirebaseApp app) =>
      FirebaseAppInfo(name: app.name, projectId: app.options.projectId);
}
