import 'app_build_config.dart';
import 'app_environment.dart';
import 'config_issue.dart';
import 'platform_configuration.dart';
import '../firebase/firebase_build_defines.dart';

/// Result of checking a set of build defines (the contents of a
/// `--dart-define-from-file` JSON document).
class BuildDefinesReport {
  const BuildDefinesReport({required this.config, required this.issues});

  /// What a build with these defines would be configured as.
  final AppBuildConfig config;
  final List<ConfigIssue> issues;
}

/// Every `--dart-define` key the app reads at build time (see [BuildDefines]).
final List<String> buildDefineKeys = <String>[
  'APP_ENV',
  'APP_NAME',
  'APP_SLOGAN',
  'APP_VERSION',
  'API_BASE_URL',
  'GOOGLE_SERVER_CLIENT_ID',
  'PUSH_TOPIC',
  'STORE_KEY',
  'ANDROID_APPLICATION_ID',
  'IOS_BUNDLE_ID',
  'FIREBASE_PROJECT_ID',
  'DEEP_LINK_HOST',
  'URL_SCHEME',
  'MERCHANT_CONFIG_ASSET',
  'NOTIFICATION_CHANNEL_ID',
  'NOTIFICATION_CHANNEL_NAME',
  'LAUNCH_WORDMARK',
  'VENDOR_PORTAL_URL',
  'VENDOR_APP_ANDROID_PACKAGE',
  'VENDOR_APP_SCHEME',
  'PDF_PREVIEW_ENGINE',
  'APPLE_SIGN_IN_ENABLED',
  'ATT_REQUEST_ENABLED',
  'META_TRACKING_ENABLED',
  'META_ADVERTISER_ID_ENABLED',
  'LAUNCH_BACKGROUND',
  ...FirebaseBuildDefines.keys,
];

/// Defines an owner decision retired, and the decision that did it.
///
/// A pipeline that still passes one of these is not broken, it is out of
/// date: the key reaches no compiled-in constant, so the value is dropped and
/// reported. It stays a **warning** even in a release build, unlike an
/// unknown define — a typo may hide a setting someone meant to apply, while a
/// retired key cannot hide anything, and failing a merchant's store build
/// over a key that was valid when their pipeline was written would be the
/// wrong trade.
const Map<String, String> retiredDefineKeys = <String, String>{
  'HEALTH_NEWS_FEED_URL': 'D-044',
};

/// Checks the build defines a pipeline is about to pass to `flutter build`.
///
/// Pure Dart on purpose: `tool/validate_build_config.dart` runs it in CI and
/// in a merchant pipeline without a device or a Flutter engine. Keys missing
/// from [defines] take the compiled-in defaults, exactly as in a real build.
///
/// With [release] the rules are the fail-closed ones for a store build:
/// `APP_ENV` must be stated and be `production`, an unknown key is an error
/// (a typo such as `APP_ENVV` would otherwise silently change nothing), and
/// the API host must not be a local or private address. [requireStoreKey]
/// (merchant builds) additionally demands `STORE_KEY`. [pubspecVersion], when
/// known, must equal `APP_VERSION` (the shop compares it with its minimum);
/// with [requirePubspecVersion] an unknown one is an error too, so a pipeline
/// cannot skip the comparison by running from another directory.
BuildDefinesReport validateBuildDefines(
  Map<String, Object?> defines, {
  bool release = false,
  bool requireStoreKey = false,
  String? pubspecVersion,
  bool requirePubspecVersion = false,
}) {
  final issues = <ConfigIssue>[];

  // Documentation keys such as "$comment" are ignored.
  final values = <String, String>{};
  defines.forEach((key, value) {
    if (key.startsWith(r'$')) return;
    final retiredBy = retiredDefineKeys[key];
    if (retiredBy != null) {
      issues.add(ConfigIssue.warning(
          'define_retired',
          'define "$key" was retired by $retiredBy and is ignored by the '
              'build; remove it from the pipeline',
          field: key));
      return;
    }
    if (!buildDefineKeys.contains(key)) {
      issues.add(release
          ? ConfigIssue.error('unknown_define',
              'unknown define "$key": it would be ignored by the build',
              field: key)
          : ConfigIssue.warning('unknown_define',
              'unknown define "$key": it would be ignored by the build',
              field: key));
      return;
    }
    if (value is Map || value is List || value == null) {
      issues.add(ConfigIssue.error(
          'define_not_scalar', '$key must be a string, number or boolean',
          field: key));
      return;
    }
    values[key] = value.toString();
  });

  String pick(String key, String fallback) => values[key] ?? fallback;

  final String? rawEnvironment = values['APP_ENV'];
  if (release) {
    final normalised = rawEnvironment?.trim().toLowerCase();
    if (normalised != 'production' && normalised != 'prod') {
      issues.add(ConfigIssue.error(
          'release_requires_production',
          rawEnvironment == null
              ? 'APP_ENV is not set: a release build must pass APP_ENV=production explicitly'
              : 'APP_ENV is "${rawEnvironment.trim()}": a release build must be APP_ENV=production',
          field: 'APP_ENV'));
    }
  }

  final config = AppBuildConfig(
    appName: pick('APP_NAME', BuildDefines.appName),
    slogan: pick('APP_SLOGAN', BuildDefines.slogan),
    appVersion: pick('APP_VERSION', BuildDefines.appVersion),
    apiBaseUrl: pick('API_BASE_URL', BuildDefines.apiBaseUrl),
    googleServerClientId:
        pick('GOOGLE_SERVER_CLIENT_ID', BuildDefines.googleServerClientId),
    pushTopic: pick('PUSH_TOPIC', BuildDefines.pushTopic),
    storeKey: pick('STORE_KEY', BuildDefines.storeKey),
    merchantConfigAsset:
        pick('MERCHANT_CONFIG_ASSET', BuildDefines.merchantConfigAsset),
    appleSignInEnabled: parseBoolDefine(
        pick('APPLE_SIGN_IN_ENABLED', BuildDefines.appleSignInEnabled)),
    attRequestEnabled: parseBoolDefine(
        pick('ATT_REQUEST_ENABLED', BuildDefines.attRequestEnabled)),
    metaTrackingEnabled: parseBoolDefine(
        pick('META_TRACKING_ENABLED', BuildDefines.metaTrackingEnabled)),
    metaAdvertiserIdEnabled: parseBoolDefine(pick(
        'META_ADVERTISER_ID_ENABLED', BuildDefines.metaAdvertiserIdEnabled)),
    launchBackground: pick('LAUNCH_BACKGROUND', BuildDefines.launchBackground),
    // A release binary is production whatever the define says, so a release
    // is validated as production.
    environment: release
        ? AppEnvironment.production
        : AppEnvironment.parse(rawEnvironment ?? 'development'),
    platform: PlatformConfiguration(
      androidApplicationId:
          pick('ANDROID_APPLICATION_ID', BuildDefines.androidApplicationId),
      iosBundleId: pick('IOS_BUNDLE_ID', BuildDefines.iosBundleId),
      firebaseProjectId:
          pick('FIREBASE_PROJECT_ID', BuildDefines.firebaseProjectId),
      deepLinkHost: pick('DEEP_LINK_HOST', BuildDefines.deepLinkHost),
      urlScheme: pick('URL_SCHEME', BuildDefines.urlScheme),
    ),
  );
  issues.addAll(config.validate());

  if (release) {
    // A merchant build must carry its own Firebase project: there is no default
    // to fall back on (D-023), so every value Firebase needs must be set.
    for (final key in _requiredFirebaseDefines) {
      if ((values[key] ?? '').trim().isEmpty) {
        issues.add(ConfigIssue.error('firebase_define_required',
            '$key is not set: a release build needs its own Firebase project (take the value from the merchant\'s Firebase files)',
            field: key));
      }
    }
    final host = config.apiBaseUri?.host ?? '';
    if (_isLocalHost(host)) {
      issues.add(const ConfigIssue.error('api_base_url_local_host',
          'API_BASE_URL points at a local or private address; a release build must reach the real server',
          field: 'API_BASE_URL'));
    }
  }
  // A typo such as "ture" parses as off; say so rather than silently shipping
  // a build without the capability the merchant asked for.
  for (final key in _boolDefineKeys) {
    final raw = values[key];
    if (!isRecognisedBoolDefine(raw)) {
      final message =
          '$key must be true or false (also 1/0, yes/no, on/off); "${raw!.trim()}" is read as false';
      issues.add(release
          ? ConfigIssue.error('bool_define_invalid', message, field: key)
          : ConfigIssue.warning('bool_define_invalid', message, field: key));
    }
  }
  final engine = pick('PDF_PREVIEW_ENGINE', BuildDefines.pdfPreviewEngine)
      .trim()
      .toLowerCase();
  if (!BuildDefines.pdfPreviewEngines.contains(engine)) {
    issues.add(ConfigIssue.error('pdf_preview_engine_invalid',
        'PDF_PREVIEW_ENGINE must be one of ${BuildDefines.pdfPreviewEngines.join(', ')}',
        field: 'PDF_PREVIEW_ENGINE'));
  }
  if (requireStoreKey && !config.hasStoreKey) {
    issues.add(const ConfigIssue.error('store_key_required',
        'STORE_KEY is empty: a merchant build must be bound to its store',
        field: 'STORE_KEY'));
  }
  if (requirePubspecVersion && pubspecVersion == null) {
    issues.add(const ConfigIssue.error('pubspec_version_unreadable',
        'the pubspec version could not be read, so APP_VERSION cannot be compared with it',
        field: 'APP_VERSION'));
  }
  if (pubspecVersion != null && config.appVersion != pubspecVersion) {
    issues.add(ConfigIssue.error('app_version_pubspec_mismatch',
        'APP_VERSION "${config.appVersion}" differs from the pubspec version "$pubspecVersion"',
        field: 'APP_VERSION'));
  }

  return BuildDefinesReport(config: config, issues: issues);
}

/// The boolean capability defines (see [parseBoolDefine]).
const List<String> _boolDefineKeys = <String>[
  'APPLE_SIGN_IN_ENABLED',
  // OI-066: whether the Syncfusion engine fetches its own document. A typo
  // here silently leaves the unbounded fetch in place, which is the thing the
  // device pass is trying to measure.
  'PDF_PREVIEW_BOUNDED',
  'ATT_REQUEST_ENABLED',
  'META_TRACKING_ENABLED',
  'META_ADVERTISER_ID_ENABLED',
];

/// The Firebase client values a release build cannot do without. The bucket
/// and the OAuth client ids are optional (empty means "none").
const List<String> _requiredFirebaseDefines = <String>[
  'FIREBASE_MESSAGING_SENDER_ID',
  'FIREBASE_ANDROID_APP_ID',
  'FIREBASE_ANDROID_API_KEY',
  'FIREBASE_IOS_APP_ID',
  'FIREBASE_IOS_API_KEY',
];

bool _isLocalHost(String host) {
  final h = host.toLowerCase();
  if (h.isEmpty) return false;
  if (h == 'localhost' || h.endsWith('.localhost') || h.endsWith('.local')) {
    return true;
  }
  final m =
      RegExp(r'^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$').firstMatch(h);
  if (m == null) return false;
  final a = int.parse(m.group(1)!);
  final b = int.parse(m.group(2)!);
  return a == 10 ||
      a == 127 ||
      a == 0 ||
      (a == 169 && b == 254) ||
      (a == 172 && b >= 16 && b <= 31) ||
      (a == 192 && b == 168);
}

/// The `major.minor.patch` of a pubspec's top-level `version:` (the build
/// number after `+` is ignored; quotes and a trailing comment are tolerated),
/// or null when it is absent or not of that form.
String? readPubspecVersion(String pubspecText) => RegExp(
        r'''^version:[ \t]*["']?([0-9]+\.[0-9]+\.[0-9]+)(?:\+[0-9A-Za-z.-]+)?["']?[ \t]*(?:#.*)?\r?$''',
        multiLine: true)
    .firstMatch(pubspecText)
    ?.group(1);
