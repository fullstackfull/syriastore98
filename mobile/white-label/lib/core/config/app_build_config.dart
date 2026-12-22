import 'app_environment.dart';
import 'config_issue.dart';
import 'platform_configuration.dart';
import 'template_identity.dart';

/// Every value that is injected at BUILD time with `--dart-define`
/// (or `--dart-define-from-file=white_label/merchant.defines.json`, the file the
/// source generator writes from the merchant manifest).
///
/// The defaults are the NEUTRAL TEMPLATE identity ([TemplateIdentity]) or empty
/// (D-023): the reusable core carries no Firebase project, API host, package
/// name, topic, login client or store of any former merchant. A plain
/// `flutter run` is an inert template build (unreachable `.invalid` API host,
/// Firebase unconfigured); every release gate refuses it. A merchant build
/// overrides all of them.
///
/// Why a class of `static const` strings rather than fields on
/// [AppBuildConfig]: Dart only allows `String.fromEnvironment` in constant
/// context, and `AppConstants` must keep exposing `const` values to the
/// hundreds of call sites that already use it.
abstract final class BuildDefines {
  static const String appName = String.fromEnvironment('APP_NAME',
      defaultValue: TemplateIdentity.appName);
  static const String slogan = String.fromEnvironment('APP_SLOGAN',
      defaultValue: TemplateIdentity.slogan);

  /// MUST match `version:` in pubspec.yaml; the shop compares it with its
  /// configured minimum (`user_app_version_control`) and groups analytics by it.
  static const String appVersion = String.fromEnvironment('APP_VERSION',
      defaultValue: TemplateIdentity.appVersion);

  /// The backend the app talks to. The template default never resolves
  /// (`.invalid`); a merchant build sets its own.
  static const String apiBaseUrl = String.fromEnvironment('API_BASE_URL',
      defaultValue: TemplateIdentity.apiBaseUrl);

  /// Google Sign-In *server* client id (public OAuth identifier, not a
  /// secret). Empty: Google sign-in is not configured for this build.
  static const String googleServerClientId =
      String.fromEnvironment('GOOGLE_SERVER_CLIENT_ID', defaultValue: '');

  /// Capability opt-ins (strings so the generator can pass JSON booleans; read
  /// them through [parseBoolDefine] or [AppBuildConfig]). All default to OFF: a
  /// merchant turns a capability on only when the store account, the native
  /// project and the legal text for it exist.
  ///
  /// `APPLE_SIGN_IN_ENABLED`: show Sign in with Apple (iOS; also needs the
  /// backend to enable it). `ATT_REQUEST_ENABLED`: ask for iOS App Tracking
  /// Transparency at launch. `META_TRACKING_ENABLED`: start Meta (Facebook) App
  /// Events and log events. `META_ADVERTISER_ID_ENABLED`: Meta may collect the
  /// advertising identifier (the manifest's `advertiser_id_collection`; it
  /// also needs `META_TRACKING_ENABLED`, and on iOS the user's ATT consent).
  static const String appleSignInEnabled =
      String.fromEnvironment('APPLE_SIGN_IN_ENABLED', defaultValue: 'false');
  static const String attRequestEnabled =
      String.fromEnvironment('ATT_REQUEST_ENABLED', defaultValue: 'false');
  static const String metaTrackingEnabled =
      String.fromEnvironment('META_TRACKING_ENABLED', defaultValue: 'false');
  static const String metaAdvertiserIdEnabled = String.fromEnvironment(
      'META_ADVERTISER_ID_ENABLED',
      defaultValue: 'false');

  /// FCM topic every install subscribes to for broadcast pushes. Empty: none.
  static const String pushTopic =
      String.fromEnvironment('PUSH_TOPIC', defaultValue: '');

  /// Stable Store Syria store identifier (NOT the numeric id, NOT the slug —
  /// both may change). Empty until Store Syria defines it; see
  /// docs/architecture/CONFIGURATION-CONTRACT.md.
  static const String storeKey =
      String.fromEnvironment('STORE_KEY', defaultValue: '');

  // Native identity, mirrored from the platform files by the generator.
  static const String androidApplicationId = String.fromEnvironment(
      'ANDROID_APPLICATION_ID',
      defaultValue: TemplateIdentity.androidApplicationId);
  static const String iosBundleId = String.fromEnvironment('IOS_BUNDLE_ID',
      defaultValue: TemplateIdentity.iosBundleId);

  /// The merchant's own Firebase project. Empty: Firebase is unconfigured
  /// (push, phone OTP and the other Firebase-dependent flows are guarded).
  static const String firebaseProjectId =
      String.fromEnvironment('FIREBASE_PROJECT_ID', defaultValue: '');
  static const String deepLinkHost =
      String.fromEnvironment('DEEP_LINK_HOST', defaultValue: '');
  static const String urlScheme = String.fromEnvironment('URL_SCHEME',
      defaultValue: TemplateIdentity.urlScheme);

  /// Default Android notification channel (internal identifiers).
  static const String notificationChannelId = String.fromEnvironment(
      'NOTIFICATION_CHANNEL_ID',
      defaultValue: TemplateIdentity.notificationChannelId);
  static const String notificationChannelName = String.fromEnvironment(
      'NOTIFICATION_CHANNEL_NAME',
      defaultValue: TemplateIdentity.notificationChannelName);

  /// Background colour of the launch sequence, `#RRGGBB`. Read it through
  /// `LaunchColors` (a bad value falls back to the template's own colour).
  static const String launchBackground = String.fromEnvironment(
      'LAUNCH_BACKGROUND',
      defaultValue: TemplateIdentity.launchBackground);

  /// Text of the launch sequence's wordmark; empty means the app name.
  static const String launchWordmark =
      String.fromEnvironment('LAUNCH_WORDMARK', defaultValue: '');

  /// "Become a merchant": the registration page, the vendor app's Android
  /// package and its URL scheme. Empty hides the entry (D-023).
  static const String vendorPortalUrl =
      String.fromEnvironment('VENDOR_PORTAL_URL', defaultValue: '');
  static const String vendorAppAndroidPackage =
      String.fromEnvironment('VENDOR_APP_ANDROID_PACKAGE', defaultValue: '');
  static const String vendorAppScheme =
      String.fromEnvironment('VENDOR_APP_SCHEME', defaultValue: '');

  /// Optional bundled merchant configuration document (a JSON asset declared
  /// in the merchant build's pubspec, e.g. `assets/config/merchant.json`).
  /// Empty by default: a plain build reads nothing and keeps the build
  /// fallback configuration.
  static const String merchantConfigAsset =
      String.fromEnvironment('MERCHANT_CONFIG_ASSET', defaultValue: '');

  /// Which viewer opens a digital product's PDF preview (LIC-3, D-021, D-039).
  /// Three values, listed in [pdfPreviewEngines]:
  ///
  /// * `syncfusion` — today's default. Carries the Syncfusion licence, and is
  ///   the only one of the three with text selection and a password dialog.
  /// * `native` — `flutter_pdfview` (MIT), which links a prebuilt PDFium
  ///   (OI-047). It supports a document password in the package; this app does
  ///   not pass one.
  /// * `platform` — `pdfx` (MIT) on the operating system's own renderer, which
  ///   ships no native binary at all. No password support on Android or iOS,
  ///   and no text selection.
  ///
  /// Build-time so a device pass can flip it without a code change:
  /// `--dart-define=PDF_PREVIEW_ENGINE=platform`. The default moves only after
  /// the device comparison in `docs/project/DEVICE-SMOKE-TEST.md` (check 11)
  /// and the owner's acceptance of what is lost (D-039).
  static const String pdfPreviewEngine =
      String.fromEnvironment('PDF_PREVIEW_ENGINE', defaultValue: 'syncfusion');

  /// Whether the Syncfusion engine fetches its document itself (OI-066).
  ///
  /// The package's network source is one line — `http.readBytes` — with no
  /// timeout, no size cap and no cancellation: a host that accepts the
  /// connection and then stalls leaves the preview turning for as long as the
  /// socket stays open, and closing the sheet does not stop the transfer.
  /// With this on, the app downloads the bytes itself with the same bounded
  /// downloader the other two engines use and hands them to the viewer.
  ///
  /// **Off by default.** The rendering is the same widget either way (the two
  /// constructors differ only in where the bytes come from), but "the same
  /// widget" is an argument, not an observation: the default moves after the
  /// device comparison in `docs/project/DEVICE-SMOKE-TEST.md` (check 11a) and
  /// the owner's acceptance. `--dart-define=PDF_PREVIEW_BOUNDED=true`.
  static const String pdfPreviewBoundedDefine =
      String.fromEnvironment('PDF_PREVIEW_BOUNDED', defaultValue: '');

  /// Read with [parseBoolDefine], like every other boolean define here, so
  /// `1`, `yes` and `on` work and the validator can report a spelling it does
  /// not know. `bool.fromEnvironment` would read `PDF_PREVIEW_BOUNDED=yes` as
  /// false without a word, which is a trap for whoever runs the device pass.
  static bool get pdfPreviewBounded => parseBoolDefine(pdfPreviewBoundedDefine);

  /// The accepted values of [pdfPreviewEngine].
  static const List<String> pdfPreviewEngines = <String>[
    'syncfusion',
    'native',
    // The platform renderers through pdfx, which ships no native binary of its
    // own: the one candidate that ends the prebuilt-PDFium notice chain
    // (LIC-3 / OI-047). Evaluation only; the default is unchanged.
    'platform',
  ];
}

/// Reads a boolean build define leniently: `true`, `1`, `yes`, `on` (any case,
/// surrounding spaces ignored) are true; everything else, including an empty or
/// unrecognised value, is [defaultValue] (false). A build define can never
/// throw at startup; the validator reports an unrecognised value instead
/// ([isRecognisedBoolDefine]).
bool parseBoolDefine(String? raw, {bool defaultValue = false}) {
  final v = raw?.trim().toLowerCase() ?? '';
  if (_trueDefines.contains(v)) return true;
  if (_falseDefines.contains(v)) return false;
  return defaultValue;
}

/// Parses a `#RRGGBB` colour (the `#` is optional, any case) into an opaque
/// ARGB integer such as `0xFF1A237E`, or null when [raw] is anything else.
int? parseHexRgb(String? raw) {
  final v = (raw ?? '').trim();
  final m = RegExp(r'^#?([0-9a-fA-F]{6})$').firstMatch(v);
  if (m == null) return null;
  return 0xFF000000 | int.parse(m.group(1)!, radix: 16);
}

/// True when [raw] is empty or one of the spellings [parseBoolDefine] knows.
bool isRecognisedBoolDefine(String? raw) {
  final v = raw?.trim().toLowerCase() ?? '';
  return v.isEmpty || _trueDefines.contains(v) || _falseDefines.contains(v);
}

const Set<String> _trueDefines = <String>{'true', '1', 'yes', 'on'};
const Set<String> _falseDefines = <String>{'false', '0', 'no', 'off'};

/// Typed, immutable view of the build-time configuration.
class AppBuildConfig {
  const AppBuildConfig({
    required this.appName,
    required this.slogan,
    required this.appVersion,
    required this.apiBaseUrl,
    required this.googleServerClientId,
    required this.pushTopic,
    required this.storeKey,
    required this.environment,
    required this.platform,
    this.merchantConfigAsset = '',
    this.appleSignInEnabled = false,
    this.attRequestEnabled = false,
    this.metaTrackingEnabled = false,
    this.metaAdvertiserIdEnabled = false,
    this.launchBackground = TemplateIdentity.launchBackground,
  });

  /// The configuration this binary was built with.
  static final AppBuildConfig current = AppBuildConfig(
    appName: BuildDefines.appName,
    slogan: BuildDefines.slogan,
    appVersion: BuildDefines.appVersion,
    apiBaseUrl: BuildDefines.apiBaseUrl,
    googleServerClientId: BuildDefines.googleServerClientId,
    pushTopic: BuildDefines.pushTopic,
    storeKey: BuildDefines.storeKey,
    environment: AppEnvironment.current,
    merchantConfigAsset: BuildDefines.merchantConfigAsset,
    appleSignInEnabled: parseBoolDefine(BuildDefines.appleSignInEnabled),
    attRequestEnabled: parseBoolDefine(BuildDefines.attRequestEnabled),
    metaTrackingEnabled: parseBoolDefine(BuildDefines.metaTrackingEnabled),
    metaAdvertiserIdEnabled:
        parseBoolDefine(BuildDefines.metaAdvertiserIdEnabled),
    launchBackground: BuildDefines.launchBackground,
    platform: const PlatformConfiguration(
      androidApplicationId: BuildDefines.androidApplicationId,
      iosBundleId: BuildDefines.iosBundleId,
      firebaseProjectId: BuildDefines.firebaseProjectId,
      deepLinkHost: BuildDefines.deepLinkHost,
      urlScheme: BuildDefines.urlScheme,
    ),
  );

  final String appName;
  final String slogan;
  final String appVersion;
  final String apiBaseUrl;
  final String googleServerClientId;
  final String pushTopic;
  final String storeKey;
  final AppEnvironment environment;
  final PlatformConfiguration platform;

  /// Asset path of the bundled merchant configuration, or empty for none.
  final String merchantConfigAsset;

  /// Capability opt-ins (`APPLE_SIGN_IN_ENABLED`, `ATT_REQUEST_ENABLED`,
  /// `META_TRACKING_ENABLED`, `META_ADVERTISER_ID_ENABLED`); off unless the
  /// build turns them on. The decisions that use them live in
  /// `CapabilityGates`.
  final bool appleSignInEnabled;
  final bool attRequestEnabled;
  final bool metaTrackingEnabled;
  final bool metaAdvertiserIdEnabled;

  /// `LAUNCH_BACKGROUND` as written (`#RRGGBB`); see [parseHexRgb].
  final String launchBackground;

  Uri? get apiBaseUri => Uri.tryParse(apiBaseUrl);

  /// True when this is a Store Syria merchant build rather than the legacy
  /// single-shop configuration.
  bool get hasStoreKey => storeKey.trim().isNotEmpty;

  static final RegExp _version = RegExp(r'^\d+\.\d+\.\d+$');

  /// Validates the build configuration. Production builds should treat any
  /// error as fatal in CI; developers get warnings only.
  List<ConfigIssue> validate() {
    final issues = <ConfigIssue>[];
    if (appName.trim().isEmpty) {
      issues.add(const ConfigIssue.error(
          'app_name_missing', 'APP_NAME is empty',
          field: 'appName'));
    }
    if (!_version.hasMatch(appVersion)) {
      issues.add(ConfigIssue.error('app_version_invalid',
          'APP_VERSION "$appVersion" is not MAJOR.MINOR.PATCH',
          field: 'appVersion'));
    }
    void templateValue(String field, String value) {
      if (!TemplateIdentity.isTemplateValue(value)) return;
      issues.add(ConfigIssue(
          environment.isProduction
              ? ConfigSeverity.error
              : ConfigSeverity.warning,
          environment.isProduction
              ? 'template_identity_in_release'
              : 'template_identity',
          '$field is the template\'s own placeholder identity; a merchant build '
          'gets its value from the merchant manifest',
          field: field));
    }

    templateValue('appName', appName);
    templateValue('apiBaseUrl', apiBaseUrl);
    final uri = apiBaseUri;
    if (uri == null || !uri.hasScheme || uri.host.isEmpty) {
      issues.add(ConfigIssue.error('api_base_url_invalid',
          'API_BASE_URL "$apiBaseUrl" is not an absolute URL',
          field: 'apiBaseUrl'));
    } else {
      if (uri.scheme != 'https') {
        final issue = environment.isProduction
            ? ConfigIssue.error('api_base_url_not_https',
                'API_BASE_URL must use https in production',
                field: 'apiBaseUrl')
            : ConfigIssue.warning(
                'api_base_url_not_https', 'API_BASE_URL does not use https',
                field: 'apiBaseUrl');
        issues.add(issue);
      }
      if (apiBaseUrl.endsWith('/')) {
        // ~20 call sites build urls as '$baseUrl/storage/...'; a trailing
        // slash turns those into '//' (some servers and CDNs 404 on that).
        final issue = environment.isProduction
            ? ConfigIssue.error('api_base_url_trailing_slash',
                'API_BASE_URL must not end with "/"', field: 'apiBaseUrl')
            : ConfigIssue.warning('api_base_url_trailing_slash',
                'API_BASE_URL ends with "/"; urls built from it will contain "//"',
                field: 'apiBaseUrl');
        issues.add(issue);
      }
      if (uri.path.isNotEmpty && uri.path != '/') {
        issues.add(const ConfigIssue.warning('api_base_url_has_path',
            'API_BASE_URL carries a path; endpoint constants already start with /api/v1',
            field: 'apiBaseUrl'));
      }
    }
    if (googleServerClientId.isNotEmpty &&
        !googleServerClientId.endsWith('.apps.googleusercontent.com')) {
      issues.add(const ConfigIssue.error('google_server_client_id_invalid',
          'GOOGLE_SERVER_CLIENT_ID is not a Google OAuth client id',
          field: 'googleServerClientId'));
    }
    if (pushTopic.isNotEmpty &&
        !RegExp(r'^[a-zA-Z0-9-_.~%]+$').hasMatch(pushTopic)) {
      issues.add(const ConfigIssue.error('push_topic_invalid',
          'PUSH_TOPIC must match the FCM topic grammar [a-zA-Z0-9-_.~%]+',
          field: 'pushTopic'));
    }
    if (environment.isProduction && !hasStoreKey) {
      issues.add(const ConfigIssue.warning('store_key_missing',
          'STORE_KEY is empty: this production build is not bound to a Store Syria store',
          field: 'storeKey'));
    }
    if (parseHexRgb(launchBackground) == null) {
      issues.add(environment.isProduction
          ? const ConfigIssue.error('launch_background_invalid',
              'LAUNCH_BACKGROUND must be a #RRGGBB colour; the launch screen would use the template colour',
              field: 'launchBackground')
          : const ConfigIssue.warning('launch_background_invalid',
              'LAUNCH_BACKGROUND must be a #RRGGBB colour; the launch screen uses the template colour',
              field: 'launchBackground'));
    }
    if (merchantConfigAsset.isNotEmpty &&
        (!merchantConfigAsset.startsWith('assets/') ||
            !merchantConfigAsset.endsWith('.json'))) {
      issues.add(const ConfigIssue.error('merchant_config_asset_invalid',
          'MERCHANT_CONFIG_ASSET must be a bundled asset path such as assets/white_label/merchant.json',
          field: 'merchantConfigAsset'));
    }
    issues.addAll(platform.validate(production: environment.isProduction));
    return issues;
  }

  /// Diagnostics-safe summary (contains no secrets).
  Map<String, Object?> describe() => <String, Object?>{
        'appName': appName,
        'appVersion': appVersion,
        'environment': environment.name,
        'apiBaseUrl': apiBaseUrl,
        'storeKey': storeKey.isEmpty ? null : storeKey,
        'pushTopic': pushTopic,
        'appleSignInEnabled': appleSignInEnabled,
        'attRequestEnabled': attRequestEnabled,
        'metaTrackingEnabled': metaTrackingEnabled,
        'metaAdvertiserIdEnabled': metaAdvertiserIdEnabled,
        'launchBackground': launchBackground,
        'android': platform.androidApplicationId,
        'ios': platform.iosBundleId,
        'firebaseProject': platform.firebaseProjectId,
      };
}
