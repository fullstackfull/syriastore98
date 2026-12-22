import 'package:firebase_core/firebase_core.dart' show FirebaseOptions;
import 'package:flutter/foundation.dart'
    show defaultTargetPlatform, kIsWeb, TargetPlatform;
import 'package:syriapharmacy/core/config/app_build_config.dart'
    show BuildDefines;
import 'package:syriapharmacy/core/firebase/firebase_build_defines.dart';

/// Firebase options for the current platform, built ONLY from the merchant's
/// build defines (`FIREBASE_*`, written by the source generator from the
/// merchant's own Firebase files; owner decisions D-019 and D-023).
///
/// There is no default project: when the defines for a platform are not all
/// set, [currentPlatformOrNull] is null, which is the explicit "Firebase
/// unconfigured" state (see `FirebaseRuntime`). [currentPlatform] throws in
/// that case, like the FlutterFire-generated class it replaces.
class DefaultFirebaseOptions {
  /// Options for the platform this binary runs on, or null when Firebase is
  /// not configured for it (or the platform has no Firebase support).
  static FirebaseOptions? get currentPlatformOrNull {
    if (kIsWeb) return null;
    switch (defaultTargetPlatform) {
      case TargetPlatform.android:
        return android;
      case TargetPlatform.iOS:
        return ios;
      default:
        return null;
    }
  }

  static FirebaseOptions get currentPlatform {
    final options = currentPlatformOrNull;
    if (options == null) {
      throw UnsupportedError(
        'Firebase is not configured for this build: set the FIREBASE_* defines '
        '(the merchant source generator writes them).',
      );
    }
    return options;
  }

  static String? _orNull(String value) => value.isEmpty ? null : value;

  static bool get _hasCommon =>
      BuildDefines.firebaseProjectId.isNotEmpty &&
      FirebaseBuildDefines.messagingSenderId.isNotEmpty;

  static FirebaseOptions? get android {
    if (!_hasCommon ||
        FirebaseBuildDefines.androidAppId.isEmpty ||
        FirebaseBuildDefines.androidApiKey.isEmpty) {
      return null;
    }
    return FirebaseOptions(
      apiKey: FirebaseBuildDefines.androidApiKey,
      appId: FirebaseBuildDefines.androidAppId,
      messagingSenderId: FirebaseBuildDefines.messagingSenderId,
      projectId: BuildDefines.firebaseProjectId,
      storageBucket: _orNull(FirebaseBuildDefines.storageBucket),
    );
  }

  static FirebaseOptions? get ios {
    if (!_hasCommon ||
        FirebaseBuildDefines.iosAppId.isEmpty ||
        FirebaseBuildDefines.iosApiKey.isEmpty) {
      return null;
    }
    return FirebaseOptions(
      apiKey: FirebaseBuildDefines.iosApiKey,
      appId: FirebaseBuildDefines.iosAppId,
      messagingSenderId: FirebaseBuildDefines.messagingSenderId,
      projectId: BuildDefines.firebaseProjectId,
      storageBucket: _orNull(FirebaseBuildDefines.storageBucket),
      androidClientId: _orNull(FirebaseBuildDefines.androidClientId),
      iosClientId: _orNull(FirebaseBuildDefines.iosClientId),
      iosBundleId: BuildDefines.iosBundleId,
    );
  }
}
