import 'config_issue.dart';
import 'template_identity.dart';

/// Native identity that can only be set when the app is BUILT.
///
/// These values live in `android/app/build.gradle.kts`, `AndroidManifest.xml`,
/// `ios/Runner/Info.plist`, `project.pbxproj`, `google-services.json` and
/// `GoogleService-Info.plist`. The Dart side cannot change them at runtime;
/// it can only know what the build pipeline declared, which is what this
/// class carries (via `--dart-define`) so that the app can report its own
/// identity consistently and tests can validate a generated configuration.
///
/// The build pipeline is responsible for writing the SAME values into the
/// native files and into these defines. See
/// docs/architecture/BUILD-AND-RELEASE-STRATEGY.md.
class PlatformConfiguration {
  const PlatformConfiguration({
    required this.androidApplicationId,
    required this.iosBundleId,
    required this.firebaseProjectId,
    required this.deepLinkHost,
    required this.urlScheme,
  });

  /// `applicationId` / `namespace` in build.gradle.kts.
  final String androidApplicationId;

  /// `PRODUCT_BUNDLE_IDENTIFIER` in project.pbxproj.
  final String iosBundleId;

  /// `project_id` in google-services.json / `PROJECT_ID` in GoogleService-Info.plist.
  final String firebaseProjectId;

  /// Host of the universal/app links the app claims (manifest intent filter,
  /// iOS associated domains). Empty when the merchant has no web shop domain yet.
  final String deepLinkHost;

  /// Custom URL scheme registered on both platforms (e.g. `acmeshop`).
  final String urlScheme;

  static final RegExp _applicationId =
      RegExp(r'^[a-zA-Z][a-zA-Z0-9_]*(\.[a-zA-Z][a-zA-Z0-9_]*)+$');
  // Apple accepts alphanumerics, hyphens and dots, but a bundle id is
  // reverse-DNS: `^[A-Za-z0-9.-]+$` also matched "Runner", ".com.x", "com..x"
  // and "com.x." — all of which configure Xcode happily and fail at upload.
  // Kept identical to `iosBundleIdPattern` in the generator's manifest reader,
  // so a manifest the generator accepts also passes the build-time gate.
  static final RegExp _bundleId =
      RegExp(r'^[A-Za-z0-9][A-Za-z0-9-]*(\.[A-Za-z0-9][A-Za-z0-9-]*)+$');
  static final RegExp _firebaseProject = RegExp(r'^[a-z][a-z0-9-]{4,29}$');
  // Lower-case ASCII labels; the TLD is letters or a punycode label
  // (xn--..., e.g. the Syrian IDN TLD). Host names are written in lower case
  // in the manifest and the associated-domains entitlement.
  static final RegExp _host = RegExp(
      r'^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+([a-z]{2,}|xn--[a-z0-9-]{1,59})$');
  static final RegExp _scheme = RegExp(r'^[a-z][a-z0-9+.-]*$');

  /// Schemes the operating system or a standard handler owns. A custom URL
  /// scheme the app registers for itself must be none of these: `https` in a
  /// browsable intent filter would offer the app for every web link, `tel` or
  /// `mailto` would compete with the dialer and the mail client.
  static const Set<String> reservedUrlSchemes = <String>{
    'http',
    'https',
    'file',
    'content',
    'tel',
    'mailto',
    'sms',
    'smsto',
    'mms',
    'mmsto',
    'geo',
    'market',
    'intent',
    'javascript',
    'data',
    'blob',
    'ftp',
    'ws',
    'wss',
    'about',
    'sip',
    'voicemail',
  };

  static final RegExp _facebookScheme = RegExp(r'^fb[0-9]+$');

  /// True for a scheme that is reserved or that another SDK registers itself
  /// (`fb<app id>` for Facebook login, `com.googleusercontent.apps.…` for
  /// Google sign-in): registering it twice makes the OS choose arbitrarily.
  static bool isReservedUrlScheme(String scheme) =>
      reservedUrlSchemes.contains(scheme) ||
      _facebookScheme.hasMatch(scheme) ||
      scheme.startsWith('com.googleusercontent.apps.');

  /// Placeholders that have shipped in native files before. A build that
  /// still carries one of these is not a merchant build.
  static const List<String> knownPlaceholders = <String>[
    'YOUR_DOMAIN_HERE',
    'YOUR_MAP_KEY_HERE',
    '1234567890',
    'com.example',
  ];

  /// `com.example` is a reserved prefix: `com.example` and `com.example.app`
  /// are placeholders, `com.examplepharma.app` is a real merchant id. The
  /// other placeholders are unambiguous strings and match as substrings.
  static bool _isPlaceholder(String value, String placeholder) =>
      placeholder == 'com.example'
          ? value == placeholder || value.startsWith('$placeholder.')
          : value.contains(placeholder);

  /// Checks the native identity. With [production] (a release / store build)
  /// the neutral template identity and a missing Firebase project are errors;
  /// in development they are warnings, because the template is inert by design
  /// (unreachable API host, Firebase unconfigured).
  List<ConfigIssue> validate({bool production = false}) {
    final issues = <ConfigIssue>[];
    void check(String field, String value, RegExp pattern, String code,
        {bool required = true}) {
      if (value.isEmpty) {
        if (required) {
          issues.add(ConfigIssue(
              production ? ConfigSeverity.error : ConfigSeverity.warning,
              '${code}_missing',
              '$field is empty',
              field: field));
        }
        return;
      }
      if (TemplateIdentity.isTemplateValue(value)) {
        issues.add(ConfigIssue(
            production ? ConfigSeverity.error : ConfigSeverity.warning,
            production ? 'template_identity_in_release' : 'template_identity',
            '$field is the template\'s own placeholder identity; a merchant build '
            'gets its value from the merchant manifest',
            field: field));
        return;
      }
      if (knownPlaceholders.any((p) => _isPlaceholder(value, p))) {
        issues.add(ConfigIssue.error('${code}_placeholder',
            '$field still carries a template placeholder',
            field: field));
        return;
      }
      if (!pattern.hasMatch(value)) {
        issues.add(ConfigIssue.error(
            '${code}_invalid', '$field "$value" is not well-formed',
            field: field));
      }
    }

    check('androidApplicationId', androidApplicationId, _applicationId,
        'android_application_id');
    check('iosBundleId', iosBundleId, _bundleId, 'ios_bundle_id');
    // An empty project id is the explicit "Firebase unconfigured" state.
    check('firebaseProjectId', firebaseProjectId, _firebaseProject,
        'firebase_project_id');
    check('deepLinkHost', deepLinkHost, _host, 'deep_link_host',
        required: false);
    check('urlScheme', urlScheme, _scheme, 'url_scheme', required: false);
    if (urlScheme.isNotEmpty && isReservedUrlScheme(urlScheme)) {
      issues.add(ConfigIssue.error(
          'url_scheme_reserved',
          'urlScheme "$urlScheme" belongs to the system or to another SDK; '
              'choose a scheme of your own (for example the store name)',
          field: 'urlScheme'));
    }

    if (androidApplicationId.isNotEmpty &&
        iosBundleId.isNotEmpty &&
        androidApplicationId != iosBundleId) {
      // Not an error: Apple and Google identifiers may legitimately differ.
      issues.add(const ConfigIssue.warning('platform_ids_differ',
          'Android applicationId and iOS bundle id differ; confirm this is intended'));
    }
    return issues;
  }

  @override
  String toString() =>
      'PlatformConfiguration(android: $androidApplicationId, ios: $iosBundleId, '
      'firebase: $firebaseProjectId, deepLinkHost: $deepLinkHost, scheme: $urlScheme)';
}
