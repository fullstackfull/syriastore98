/// The identity of the reusable white-label TEMPLATE itself (D-023).
///
/// The template is not a merchant: it carries no Firebase project, no API host,
/// no package name, no brand and no contact of any real shop. Everything here
/// is deliberately synthetic and **refused by every release gate**
/// (`template_identity_in_release`), so a store build can never go out with the
/// template's identity. A merchant's generated source replaces all of it from
/// the merchant manifest (`docs/architecture/MERCHANT-MANIFEST.md`).
///
/// Pure Dart (no Flutter import) so the command-line tools and the generator
/// can read it.
abstract final class TemplateIdentity {
  /// Launcher / display name.
  static const String appName = 'White Label App';

  static const String slogan = '';

  /// Template version; pubspec `version:` starts from the same value.
  static const String appVersion = '1.0.0';

  /// The reserved `.invalid` top-level domain never resolves (RFC 6761), so an
  /// un-generated build cannot reach anybody's backend by accident.
  static const String apiBaseUrl = 'https://api.template.invalid';

  /// Reserved `com.example` prefix: refused by the placeholder rule and by the
  /// stores.
  static const String androidApplicationId = 'com.example.whitelabel';
  static const String iosBundleId = 'com.example.whitelabel';

  /// The Android `namespace` / Kotlin package of the template. It is fixed for
  /// every merchant (the application id is what differs) and carries no brand.
  static const String androidNamespace = 'app.whitelabel.core';

  static const String urlScheme = 'whitelabelapp';

  /// The launch surface's background (`LAUNCH_BACKGROUND`, `#RRGGBB`): the
  /// template's own colour, the same as the native
  /// `android/app/src/main/res/values/colors.xml` launch_background.
  static const String launchBackground = '#1A237E';

  /// FCM default notification channel (internal; not shown as a brand).
  static const String notificationChannelId = 'default_channel';
  static const String notificationChannelName = 'Notifications';

  /// True when [value] is one of the template's own placeholder identities.
  static bool isTemplateValue(String value) {
    final v = value.trim();
    if (v.isEmpty) return false;
    if (v == appName ||
        v == androidApplicationId ||
        v == urlScheme ||
        v == androidNamespace) {
      return true;
    }
    final host = Uri.tryParse(v)?.host ?? '';
    return host == 'template.invalid' || host.endsWith('.template.invalid');
  }
}
