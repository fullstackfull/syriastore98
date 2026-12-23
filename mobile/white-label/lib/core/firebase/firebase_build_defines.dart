/// Build-time Firebase *client* configuration (owner decisions D-019, D-023):
/// one independent, merchant-owned Firebase project per merchant, supplied with
/// `--dart-define` / `--dart-define-from-file` like every other merchant
/// variable. All values are public mobile-client configuration (they ship
/// inside the app); server-side credentials (Admin service accounts, FCM HTTP
/// v1 authentication) never appear here or anywhere in the app.
///
/// **There are no defaults.** Every value is empty unless the merchant's build
/// sets it, and an empty configuration is the explicit "Firebase unconfigured"
/// state (`FirebaseRuntime`): Firebase-dependent flows are guarded, and a
/// release build with missing Firebase values fails `tool/validate_build_config.dart`
/// instead of falling back to some other project. The project id itself is
/// `FIREBASE_PROJECT_ID` (see `BuildDefines`).
///
/// Pure Dart on purpose (no firebase_core import) so the command-line tools
/// can read it.
abstract final class FirebaseBuildDefines {
  static const String messagingSenderId =
      String.fromEnvironment('FIREBASE_MESSAGING_SENDER_ID', defaultValue: '');
  static const String storageBucket =
      String.fromEnvironment('FIREBASE_STORAGE_BUCKET', defaultValue: '');

  static const String androidApiKey =
      String.fromEnvironment('FIREBASE_ANDROID_API_KEY', defaultValue: '');
  static const String androidAppId =
      String.fromEnvironment('FIREBASE_ANDROID_APP_ID', defaultValue: '');
  static const String androidClientId =
      String.fromEnvironment('FIREBASE_ANDROID_CLIENT_ID', defaultValue: '');

  static const String iosApiKey =
      String.fromEnvironment('FIREBASE_IOS_API_KEY', defaultValue: '');
  static const String iosAppId =
      String.fromEnvironment('FIREBASE_IOS_APP_ID', defaultValue: '');
  static const String iosClientId =
      String.fromEnvironment('FIREBASE_IOS_CLIENT_ID', defaultValue: '');

  /// Every key of this class, for the build-define validator.
  static const List<String> keys = <String>[
    'FIREBASE_MESSAGING_SENDER_ID',
    'FIREBASE_STORAGE_BUCKET',
    'FIREBASE_ANDROID_API_KEY',
    'FIREBASE_ANDROID_APP_ID',
    'FIREBASE_ANDROID_CLIENT_ID',
    'FIREBASE_IOS_API_KEY',
    'FIREBASE_IOS_APP_ID',
    'FIREBASE_IOS_CLIENT_ID',
  ];
}
