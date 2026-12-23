import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/config/platform_configuration.dart';
import 'package:syriapharmacy/core/config/publishing_identity.dart'
    show looksLikeSecretValue;
import 'package:syriapharmacy/core/config/safe_echo.dart';

import 'asset_slots.dart';
import 'ios_usage_descriptions.dart';

/// The merchant manifest (schema 1): the single source of truth for everything
/// merchant-specific in a generated source tree (owner directive D-023,
/// `docs/architecture/MERCHANT-MANIFEST.md`).
///
/// Store Syria (or any producer) stores a versioned manifest per merchant; the
/// generator applies it to a copy of the master template. Nothing here is a
/// secret: signing material, backend secrets and Firebase Admin credentials are
/// not manifest fields, and any secret-looking value is refused.
///
/// Parsing never throws: [parseMerchantManifest] returns the typed manifest
/// when the document is structurally sound plus every issue found, so a
/// pipeline can show all problems at once. Unknown keys are errors (the
/// manifest is machine-made; a typo must not silently change nothing).
class MerchantManifest {
  const MerchantManifest({
    required this.metaId,
    required this.revision,
    required this.storeKey,
    required this.app,
    required this.android,
    required this.ios,
    required this.apiBaseUrl,
    required this.urlScheme,
    required this.deepLinkHosts,
    required this.deepLinkPathPrefixes,
    required this.androidClientFile,
    required this.iosClientFile,
    required this.googleServerClientId,
    required this.facebook,
    required this.appleSignIn,
    required this.broadcastTopic,
    required this.channelId,
    required this.channelName,
    required this.accentColor,
    required this.launchBackground,
    required this.adaptiveIconBackground,
    required this.assets,
    required this.vendorPortal,
    required this.runtime,
    required this.publishing,
  });

  final String metaId;
  final int revision;
  final String storeKey;
  final ManifestApp app;
  final ManifestAndroid android;
  final ManifestIos ios;
  final String apiBaseUrl;
  final String urlScheme;
  final List<String> deepLinkHosts;
  final List<String> deepLinkPathPrefixes;

  /// Bundle-relative paths of the merchant's own Firebase client files.
  final String androidClientFile;
  final String iosClientFile;

  final String googleServerClientId;
  final ManifestFacebook? facebook;
  final bool appleSignIn;

  final String broadcastTopic;
  final String channelId;
  final String channelName;
  final String accentColor;
  final String launchBackground;

  /// The flat colour behind the adaptive launcher icon's foreground. Empty when
  /// the merchant supplies no adaptive layers; otherwise its own value or, when
  /// it names none, [launchBackground] — one brand surface, not an invented one
  /// (P3-6).
  final String adaptiveIconBackground;

  /// Asset slot -> bundle-relative path (a file, or a directory for sets).
  final Map<String, String> assets;

  final ManifestVendorPortal? vendorPortal;

  /// The embedded runtime document (`MerchantRuntimeConfig` wire format), or
  /// null for the generator to derive a minimal one.
  final Map<String, Object?>? runtime;

  /// The merchant's publishing identity document (identifiers and secret
  /// references only).
  final Map<String, Object?> publishing;

  /// `runtime.locales.default` of the embedded runtime document, trimmed, or
  /// null when the merchant declares no default language. It decides which text
  /// of a localized value is the one native files carry (see
  /// [ManifestUsageDescription.baseLocale]).
  String? get defaultLocale {
    final locales = runtime?['locales'];
    if (locales is! Map) return null;
    final value = locales['default'];
    if (value is! String) return null;
    final trimmed = value.trim();
    return trimmed.isEmpty ? null : trimmed;
  }
}

class ManifestApp {
  const ManifestApp({
    required this.name,
    required this.slogan,
    required this.description,
    required this.version,
    required this.buildNumber,
    required this.launchWordmark,
  });
  final String name;
  final String slogan;
  final String description;
  final String version;
  final int buildNumber;
  final String launchWordmark;
}

class ManifestAndroid {
  const ManifestAndroid({
    required this.applicationId,
    required this.mapsApiKey,
    required this.permissionGroups,
  });
  final String applicationId;
  final String mapsApiKey;

  /// Capability groups of the permission block, or null for the template's
  /// full default set.
  final List<String>? permissionGroups;
}

class ManifestIos {
  const ManifestIos({
    required this.bundleId,
    required this.pushEnvironment,
    required this.mapsApiKey,
    required this.displayName,
    required this.trackingUsageDescription,
    required this.usageDescriptions,
  });
  final String bundleId;
  final String pushEnvironment;
  final String mapsApiKey;
  final String displayName;

  /// The App Tracking Transparency purpose string (Info.plist
  /// `NSUserTrackingUsageDescription`); empty when the app does not track.
  final String trackingUsageDescription;

  /// Permission purpose strings by slot (`iosUsageDescriptionSlots`), sorted by
  /// slot. Empty when the merchant configures none, and then every slot keeps
  /// the template's own sentence.
  final Map<String, ManifestUsageDescription> usageDescriptions;
}

/// One iOS permission purpose string: the same sentence for every language, or
/// one sentence per locale (`ios.usage_descriptions.<slot>`).
class ManifestUsageDescription {
  const ManifestUsageDescription.plain(String text)
      : plain = text,
        byLocale = const <String, String>{};

  /// [byLocale] must be sorted by locale and non-empty (the parser builds it
  /// that way), so everything derived from it is deterministic.
  const ManifestUsageDescription.localized(this.byLocale) : plain = null;

  /// The sentence for every language, or null when [byLocale] holds one per
  /// locale.
  final String? plain;

  /// Locale (`ar`, `pt-BR`) -> sentence, sorted by locale; empty for a plain
  /// value.
  final Map<String, String> byLocale;

  bool get isLocalized => plain == null;

  /// The locale whose sentence goes into `Info.plist`: the merchant's own
  /// default language ([MerchantManifest.defaultLocale], i.e.
  /// `runtime.locales.default`) when this slot has a sentence for it, else the
  /// alphabetically first locale. Null for a plain value.
  ///
  /// `Info.plist` holds exactly one sentence per key and is the fallback for
  /// every language iOS does not find a `<locale>.lproj/InfoPlist.strings` for,
  /// so the merchant's own language is the better fallback than whatever sorts
  /// first; the alphabetical rule only has to be *a* fixed choice, never a
  /// guess that changes between two runs.
  String? baseLocale(String? defaultLocale) {
    if (byLocale.isEmpty) return null;
    final codes = byLocale.keys.toList()..sort();
    if (defaultLocale != null) {
      final wanted = defaultLocale.toLowerCase();
      for (final code in codes) {
        if (code.toLowerCase() == wanted) return code;
      }
    }
    return codes.first;
  }

  /// The sentence `Info.plist` carries for [defaultLocale] (see [baseLocale]).
  String baseText(String? defaultLocale) =>
      plain ?? byLocale[baseLocale(defaultLocale)]!;
}

class ManifestFacebook {
  const ManifestFacebook({
    required this.appId,
    required this.clientToken,
    this.autoInit = true,
    this.autoLogAppEvents = false,
    this.advertiserIdCollection = false,
  });
  final String appId;

  /// Semi-public (it ships in the app) but never logged.
  final String clientToken;

  /// Meta SDK switches (Android manifest meta-data, iOS Info.plist). Login needs
  /// the SDK initialised; automatic event logging and advertiser-id collection
  /// are off unless the merchant turns them on (and then needs the tracking
  /// purpose string on iOS).
  final bool autoInit;
  final bool autoLogAppEvents;
  final bool advertiserIdCollection;
}

class ManifestVendorPortal {
  const ManifestVendorPortal({
    required this.registrationUrl,
    required this.androidPackage,
    required this.appScheme,
  });
  final String registrationUrl;
  final String androidPackage;
  final String appScheme;
}

class ManifestParseResult {
  const ManifestParseResult(this.manifest, this.issues);

  /// Non-null only when the document had no error.
  final MerchantManifest? manifest;
  final List<ConfigIssue> issues;
  bool get ok => manifest != null && !issues.hasErrors;
}

/// The asset slots a manifest may fill (see `asset_slots.dart` for what each
/// one writes and which ones every export must fill).
List<String> get manifestAssetSlots => assetSlotNames;

/// Permission capability groups of the Android manifest block. A group in
/// [retiredPermissionGroups] is still listed here, so a manifest written
/// before the decision keeps validating.
const List<String> manifestPermissionGroups = <String>[
  'notifications',
  'exact_alarms',
  'location',
  'storage',
  'media_audio',
  'bluetooth',
];

/// Permission groups an owner decision retired, and the decision that did it.
///
/// The group name stays valid in a manifest — refusing it would invalidate a
/// document that was correct when it was written — but it contributes no
/// permission to the generated AndroidManifest and is reported, so nobody
/// believes a capability was granted.
const Map<String, String> retiredPermissionGroups = <String, String>{
  'exact_alarms': 'D-044',
};

/// The application ids the template's Gradle block accepts (lower-case,
/// dot-separated segments starting with a letter); identical to the check in
/// android/app/build.gradle.kts so a manifest the generator accepts also builds.
final RegExp androidApplicationIdPattern =
    RegExp(r'^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$');

/// An iOS bundle id as Apple accepts it: alphanumerics, hyphens and dots in
/// reverse-DNS form, at least two labels, no empty label and no underscore
/// (Apple's rule is "alphanumeric characters, hyphens and periods"; a dotless
/// or dot-edged id is what gets rejected at upload time, long after this tool
/// has handed the merchant a source tree). Case is kept: unlike the Android
/// application id, Apple's is not lower-cased by convention.
final RegExp iosBundleIdPattern =
    RegExp(r'^[A-Za-z0-9][A-Za-z0-9-]*(\.[A-Za-z0-9][A-Za-z0-9-]*)+$');

/// An Android package name as it appears in `<package android:name>`: the id of
/// the vendor's own, already published app, which the merchant cannot rename.
/// Android allows letters of either case, digits and underscores in a segment
/// (each starting with a letter, at least two segments) and package names are
/// case-sensitive, so the manifest must be able to name the app exactly. The
/// lower-case rule of [androidApplicationIdPattern] is for the template's OWN id.
final RegExp androidPackageNamePattern =
    RegExp(r'^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$');

// A literal path prefix as android:pathPrefix reads it (it does not expand "*",
// and a request path never holds "?" or "#"): ASCII only, no space, control
// character, backslash, quote or angle bracket. Variable references ($( and ${)
// are refused before this check, by the reader.
final RegExp _pathPrefix = RegExp(r"^/[A-Za-z0-9._~%!$&'()+,;=:@/-]*$");
final RegExp _hexColor = RegExp(r'^#[0-9A-Fa-f]{6}$');
// x.y.z with each component at most nine digits (0..999999999): pub_semver
// reads a component with int.parse, so a longer one makes `flutter pub get` fail
// on the stamped pubspec although the generator had reported success. Nine
// digits also keep the iOS and Android version strings far from any limit.
final RegExp _version = RegExp(r'^[0-9]{1,9}\.[0-9]{1,9}\.[0-9]{1,9}$');
final RegExp _storeKey = RegExp(r'^[A-Za-z0-9][A-Za-z0-9_-]{3,63}$');
final RegExp _topic = RegExp(r'^[a-zA-Z0-9\-_.~%]{1,200}$');
final RegExp _safePath = RegExp(r'^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$');
// Starts with a letter and is not a word aapt would type as a boolean, float
// or null: a channel id written as android:value="10001" becomes an integer
// and FCM would then not find the channel.
final RegExp _channelId = RegExp(r'^[A-Za-z][A-Za-z0-9_.-]{0,63}$');
const Set<String> _channelIdTypedWords = <String>{
  'true',
  'false',
  'null',
  'nan',
  'inf',
  'infinity',
};
final RegExp _googleClientId =
    RegExp(r'^[0-9]{6,}-[a-z0-9]+\.apps\.googleusercontent\.com$');
final RegExp _digits = RegExp(r'^[0-9]{5,20}$');
final RegExp _forbiddenKeyName = RegExp(
    r'(password|passwd|passphrase|private_?key|client_?secret|keystore|service_?account|p12|jks|admin_?sdk|api_?secret)',
    caseSensitive: false);

/// Parses and validates [json] (the decoded manifest document).
ManifestParseResult parseMerchantManifest(Object? json) {
  final issues = <ConfigIssue>[];
  if (json is! Map) {
    issues.add(const ConfigIssue.error(
        'manifest_not_object', 'the manifest must be a JSON object'));
    return ManifestParseResult(null, issues);
  }
  if (_exceedsDepth(json, _maxManifestDepth)) {
    issues.add(const ConfigIssue.error('manifest_too_deep',
        'the manifest is nested too deeply to be a manifest'));
    return ManifestParseResult(null, issues);
  }
  if (_hasNonStringKey(json)) {
    // jsonDecode only makes string keys; a document built in code may not, and
    // the typed readers below would throw on it.
    issues.add(const ConfigIssue.error('manifest_key_not_string',
        'every key of the manifest and of its objects must be a string'));
    return ManifestParseResult(null, issues);
  }
  _checkNumbers(json, issues);
  final root = _Obj(Map<String, Object?>.from(json), '', issues);
  _scanForbidden(json, '', issues);

  final schema = json['schema_version'];
  if (schema != 1) {
    issues.add(ConfigIssue.error('manifest_schema_unsupported',
        'only "schema_version": 1 is understood (got ${schema.runtimeType == int ? schema : 'none'})',
        field: 'schema_version'));
    return ManifestParseResult(null, issues);
  }
  root.take('schema_version');
  root.take(r'$comment');

  final meta = root.obj('meta', required: true);
  final metaId = meta?.string('id',
          required: true, pattern: RegExp(r'^[A-Za-z0-9_.:-]{1,80}$')) ??
      '';
  final revision = meta?.integer('revision', required: true, min: 1) ?? 0;
  meta?.done();

  final store = root.obj('store', required: true);
  final storeKey = store?.string('key',
          required: true, pattern: _storeKey, code: 'store_key_invalid') ??
      '';
  store?.done();

  final app = root.obj('app', required: true);
  final appName = app?.string('name', required: true, min: 1, max: 30) ?? '';
  final slogan = app?.string('slogan', max: 80) ?? '';
  final description = app?.string('description', max: 400) ?? '';
  final version = app?.string('version',
          required: true, pattern: _version, code: 'app_version_invalid') ??
      '';
  // Android's versionCode is a 32-bit integer and Google Play stops at
  // 2100000000.
  final buildNumber =
      app?.integer('build_number', required: true, min: 1, max: 2100000000) ??
          0;
  final wordmark = app?.string('launch_wordmark', max: 30) ?? '';
  app?.done();

  final android = root.obj('android', required: true);
  final applicationId = android?.string('application_id',
          required: true,
          pattern: androidApplicationIdPattern,
          code: 'android_application_id_unsupported') ??
      '';
  final androidMaps = android?.string('maps_api_key', max: 80) ?? '';
  var groups = android?.stringList('permission_groups', maxItems: 12);
  if (groups != null) {
    for (final g in groups) {
      if (retiredPermissionGroups.containsKey(g)) {
        issues.add(ConfigIssue.warning(
            'permission_group_retired',
            'permission group "$g" was retired by ${retiredPermissionGroups[g]} '
                'and grants nothing; remove it from the manifest',
            field: 'android.permission_groups'));
        continue;
      }
      if (!manifestPermissionGroups.contains(g)) {
        issues.add(ConfigIssue.error('permission_group_unknown',
            'unknown permission group "${safeEcho(g)}" (known: ${manifestPermissionGroups.join(', ')})',
            field: 'android.permission_groups'));
      }
    }
    // A retired group must not reach the Android transform at all.
    groups = groups
        .where((g) => !retiredPermissionGroups.containsKey(g))
        .toList(growable: false);
  }
  android?.done();

  final ios = root.obj('ios', required: true);
  final bundleId = ios?.string('bundle_id',
          required: true,
          pattern: iosBundleIdPattern,
          code: 'ios_bundle_id_unsupported') ??
      '';
  final push = ios?.string('push_environment') ?? 'production';
  if (!const {'production', 'development'}.contains(push)) {
    issues.add(ConfigIssue.error('push_environment_invalid',
        'ios.push_environment must be "production" or "development"',
        field: 'ios.push_environment'));
  }
  final iosMaps = ios?.string('maps_api_key', max: 80) ?? '';
  final iosDisplay = ios?.string('display_name', max: 30) ?? '';
  // The ATT purpose string is one of iOS's permission sentences, so it gets
  // the same rule as the rest of them (`usage_descriptions`): one line, no
  // control character, because a raw line break ends an entry in a `.strings`
  // file and a tab in a plist sentence is never intended.
  final iosTracking = ios?.string('tracking_usage_description', max: 200) ?? '';
  if (_hasControlCharacter(iosTracking)) {
    issues.add(ConfigIssue.error(
        'value_invalid_characters',
        '"ios.tracking_usage_description" must be one line: it contains a '
            'control character',
        field: 'ios.tracking_usage_description'));
  }
  final iosUsage = _usageDescriptions(ios, issues);
  ios?.done();

  final api = root.obj('api', required: true);
  final baseUrl = api?.string('base_url', required: true) ?? '';
  _checkWebUrl(baseUrl, 'api.base_url', issues, allowQuery: false);
  api?.done();

  final links = root.obj('links', required: true);
  final scheme = links?.string('url_scheme', required: true) ?? '';
  final hosts =
      links?.stringList('deep_link_hosts', maxItems: 5) ?? const <String>[];
  final prefixes =
      links?.stringList('path_prefixes', maxItems: 30) ?? const <String>[];
  for (var i = 0; i < prefixes.length; i++) {
    if (!_pathPrefix.hasMatch(prefixes[i]) || prefixes[i].contains('..')) {
      issues.add(ConfigIssue.error(
          'deep_link_path_invalid',
          'a deep-link path prefix must start with "/", use only letters, '
              'digits and ._~%!\$&\'()+,;=:@/- and hold no ".."',
          field: 'links.path_prefixes[$i]'));
    }
  }
  final seenHosts = <String>{};
  for (var i = 0; i < hosts.length; i++) {
    if (hosts[i].isEmpty) {
      issues.add(ConfigIssue.error(
          'deep_link_host_invalid', 'a deep-link host must not be empty',
          field: 'links.deep_link_hosts[$i]'));
    } else if (!seenHosts.add(hosts[i])) {
      issues.add(ConfigIssue.error(
          'deep_link_host_duplicate', 'a deep-link host is listed twice',
          field: 'links.deep_link_hosts[$i]'));
    }
  }
  if (hosts.isEmpty && prefixes.isNotEmpty) {
    issues.add(const ConfigIssue.warning(
        'deep_link_paths_without_host',
        'links.path_prefixes only narrow a host\'s verified links; without '
            'any links.deep_link_hosts they are ignored',
        field: 'links.path_prefixes'));
  }
  links?.done();

  final firebase = root.obj('firebase', required: true);
  final androidFile =
      firebase?.string('android_client_file', required: true) ?? '';
  final iosFile = firebase?.string('ios_client_file', required: true) ?? '';
  firebase?.done();
  _safeRelative(androidFile, 'firebase.android_client_file', issues);
  _safeRelative(iosFile, 'firebase.ios_client_file', issues);

  final signIn = root.obj('sign_in');
  var googleClient = '';
  ManifestFacebook? facebook;
  var apple = false;
  if (signIn != null) {
    final google = signIn.obj('google');
    googleClient = google?.string('server_client_id',
            pattern: _googleClientId,
            code: 'google_server_client_id_invalid') ??
        '';
    google?.done();
    final fb = signIn.obj('facebook');
    if (fb != null) {
      final appId = fb.string('app_id',
              required: true,
              pattern: _digits,
              code: 'facebook_app_id_invalid') ??
          '';
      final token = fb.string('client_token', max: 64) ?? '';
      facebook = ManifestFacebook(
        appId: appId,
        clientToken: token,
        autoInit: fb.boolean('auto_init') ?? true,
        autoLogAppEvents: fb.boolean('auto_log_app_events') ?? false,
        advertiserIdCollection: fb.boolean('advertiser_id_collection') ?? false,
      );
      fb.done();
    }
    final ap = signIn.obj('apple');
    apple = ap?.boolean('enabled') ?? false;
    ap?.done();
    signIn.done();
  }

  final notifications = root.obj('notifications');
  var topic = '';
  var channelId = '';
  var channelName = '';
  var accent = '';
  if (notifications != null) {
    topic = notifications.string('broadcast_topic',
            pattern: _topic, code: 'push_topic_invalid') ??
        '';
    final channel = notifications.obj('default_channel');
    channelId = channel?.string('id',
            required: true,
            pattern: _channelId,
            code: 'notification_channel_id_invalid') ??
        '';
    if (_channelIdTypedWords.contains(channelId.toLowerCase())) {
      issues.add(const ConfigIssue.error('notification_channel_id_invalid',
          'the channel id would be read as a number or boolean in the manifest',
          field: 'notifications.default_channel.id'));
      channelId = '';
    }
    channelName =
        channel?.string('name', required: true, min: 1, max: 40) ?? '';
    channel?.done();
    accent = notifications.string('accent_color',
            pattern: _hexColor, code: 'color_invalid') ??
        '';
    notifications.done();
  }

  final branding = root.obj('branding');
  var launchBackground = '';
  var adaptiveIconBackground = '';
  final assets = <String, String>{};
  if (branding != null) {
    launchBackground = branding.string('launch_background',
            pattern: _hexColor, code: 'color_invalid') ??
        '';
    adaptiveIconBackground = branding.string('adaptive_icon_background',
            pattern: _hexColor, code: 'color_invalid') ??
        '';
    final slots = branding.obj('assets');
    if (slots != null) {
      for (final key in slots.keys.toList()..sort()) {
        if (!assetSlots.containsKey(key)) {
          issues.add(ConfigIssue.error('asset_slot_unknown',
              'unknown asset slot "${safeEcho(key)}" (known: ${manifestAssetSlots.join(', ')})',
              field: 'branding.assets.${safeEcho(key)}'));
          slots.take(key);
          continue;
        }
        final path = slots.string(key, required: true) ?? '';
        if (_safeRelative(path, 'branding.assets.$key', issues)) {
          assets[key] = path;
        }
      }
      slots.done();
    }
    branding.done();
  }
  // The adaptive launcher icon needs BOTH halves, and the generator keeps or
  // removes it as a unit. The two fields are independent in the schema (the
  // slot is optional on purpose), so a manifest can arrive with one and not the
  // other — a platform form that asks for the colour before the artwork
  // produces exactly that — and either half alone used to decide the whole
  // icon.
  final hasAdaptiveSlot = assets.containsKey('adaptive_icon_android');
  if (adaptiveIconBackground.isNotEmpty && !hasAdaptiveSlot) {
    issues.add(const ConfigIssue.warning(
        'adaptive_icon_background_without_slot',
        'branding.adaptive_icon_background is set but branding.assets.adaptive_icon_android is not: '
            'this export has no adaptive icon, so the colour reaches nothing',
        field: 'branding.adaptive_icon_background'));
  }
  // The colour the icon actually gets is the explicit field, else
  // `launch_background` (see where the manifest object is built); only when
  // both are absent does the icon have no background.
  if (hasAdaptiveSlot &&
      adaptiveIconBackground.isEmpty &&
      launchBackground.isEmpty) {
    issues.add(const ConfigIssue.error(
        'adaptive_icon_background_missing',
        'branding.assets.adaptive_icon_android needs a background colour: set '
            'branding.adaptive_icon_background (or branding.launch_background), '
            'because an adaptive icon draws the foreground over it',
        field: 'branding.adaptive_icon_background'));
  }

  // An export must never ship the template's neutral art in a visible place
  // (launcher icon, splash, logo) because the merchant left a slot out.
  for (final slot in requiredAssetSlots) {
    if (!assets.containsKey(slot)) {
      issues.add(ConfigIssue.error('asset_slot_required',
          'branding.assets.$slot is required: an export would otherwise keep the template\'s neutral art',
          field: 'branding.assets.$slot'));
    }
  }

  final integrations = root.obj('integrations');
  ManifestVendorPortal? vendor;
  if (integrations != null) {
    final v = integrations.obj('vendor_portal');
    if (v != null) {
      final vendorScheme = v.string('app_scheme',
              max: 60,
              pattern: RegExp(r'^[a-z][a-z0-9+.-]*$'),
              code: 'vendor_app_scheme_invalid') ??
          '';
      if (PlatformConfiguration.isReservedUrlScheme(vendorScheme)) {
        issues.add(const ConfigIssue.error('vendor_app_scheme_invalid',
            'integrations.vendor_portal.app_scheme is a system or web scheme',
            field: 'integrations.vendor_portal.app_scheme'));
      }
      final registrationUrl = v.string('registration_url', max: 300) ?? '';
      _checkWebUrl(registrationUrl,
          'integrations.vendor_portal.registration_url', issues);
      vendor = ManifestVendorPortal(
        registrationUrl: registrationUrl,
        androidPackage: v.string('android_package',
                max: 150,
                pattern: androidPackageNamePattern,
                code: 'vendor_app_package_invalid') ??
            '',
        appScheme: vendorScheme,
      );
      v.done();
    }
    integrations.retired('health_news_feed_url', 'D-044',
        'the health tools are no longer part of the product');
    integrations.done();
  }

  Map<String, Object?>? runtime;
  if (root.has('runtime')) {
    final value = root.take('runtime');
    if (value is Map) {
      runtime = Map<String, Object?>.from(value);
    } else {
      issues.add(const ConfigIssue.error(
          'wrong_type', '"runtime" must be an object',
          field: 'runtime'));
    }
  }
  Map<String, Object?> publishing = const <String, Object?>{};
  if (root.has('publishing')) {
    final value = root.take('publishing');
    if (value is Map) {
      publishing = Map<String, Object?>.from(value);
    } else {
      issues.add(const ConfigIssue.error(
          'wrong_type', '"publishing" must be an object',
          field: 'publishing'));
    }
  } else {
    issues.add(const ConfigIssue.error('missing_required',
        '"publishing" (the merchant\'s publishing identity) is required',
        field: 'publishing'));
  }
  // OI-004. Both of these documents are embedded whole: the runtime one is
  // bundled for `MerchantRuntimeConfig`, the publishing one drives the store
  // listing. Their URLs never passed a check, and the one that matters is the
  // scheme — the template ships with cleartext off (D-026), so an `http://`
  // host does not produce an insecure app, it produces a broken one, and only
  // a device run shows it.
  if (runtime != null) _checkEmbeddedUrls(runtime, 'runtime', issues);
  if (publishing.isNotEmpty) {
    _checkEmbeddedUrls(publishing, 'publishing', issues);
  }

  root.done();

  if (issues.hasErrors) return ManifestParseResult(null, issues);
  return ManifestParseResult(
    MerchantManifest(
      metaId: metaId,
      revision: revision,
      storeKey: storeKey,
      app: ManifestApp(
        name: appName,
        slogan: slogan,
        description: description,
        version: version,
        buildNumber: buildNumber,
        launchWordmark: wordmark,
      ),
      android: ManifestAndroid(
        applicationId: applicationId,
        mapsApiKey: androidMaps,
        permissionGroups: groups,
      ),
      ios: ManifestIos(
        bundleId: bundleId,
        pushEnvironment: push,
        mapsApiKey: iosMaps,
        displayName: iosDisplay,
        trackingUsageDescription: iosTracking,
        usageDescriptions: iosUsage,
      ),
      apiBaseUrl: baseUrl,
      urlScheme: scheme,
      deepLinkHosts: hosts,
      deepLinkPathPrefixes: prefixes,
      androidClientFile: androidFile,
      iosClientFile: iosFile,
      googleServerClientId: googleClient,
      facebook: facebook,
      appleSignIn: apple,
      broadcastTopic: topic,
      channelId: channelId,
      channelName: channelName,
      accentColor: accent,
      launchBackground: launchBackground,
      assets: Map<String, String>.unmodifiable(assets),
      adaptiveIconBackground: adaptiveIconBackground.isNotEmpty
          ? adaptiveIconBackground
          : (assets.containsKey('adaptive_icon_android')
              ? launchBackground
              : ''),
      vendorPortal: vendor,
      runtime: runtime,
      publishing: publishing,
    ),
    issues,
  );
}

// Whitespace, control characters, bidi/format characters and the backslash
// (which some URL parsers read as "/", so two parsers would disagree about the
// host) have no place in a URL the app opens.
final RegExp _urlForbiddenChar = RegExp(
    r'[\s\u0000-\u001f\u007f-\u009f\u200b-\u200f\u2028-\u202f\u2060-\u206f\ufeff\\]');
// An ASCII host name (IDN hosts are written in punycode): labels of letters,
// digits and hyphens, none starting or ending with a hyphen. A dotted IPv4
// address matches too; an IPv6 literal does not.
final RegExp _dnsHost = RegExp(
    r'^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$');
// Query parameter names that carry a credential (compared lower-case, without
// "-", "_" and "."); the URL ships inside the app, so none may be in it.
const Set<String> _credentialQueryNames = <String>{
  'token',
  'accesstoken',
  'idtoken',
  'refreshtoken',
  'authtoken',
  'secret',
  'clientsecret',
  'password',
  'passwd',
  'pwd',
  'apikey',
  'accesskey',
  'secretkey',
  'auth',
  'authorization',
  'signature',
  'sessionid',
  'credential',
  'credentials',
};

/// Walks an embedded document and checks every value that **is** a URL (OI-004).
///
/// Generic on purpose: the runtime document grows with the platform, and a URL
/// added to it later must not need this file edited before it is checked. Only
/// a value that starts with a web scheme is treated as a URL, so free text that
/// merely mentions one (an address, a slogan) is left alone. Never echoes a
/// value — a URL can carry a password — only the path that leads to it.
void _checkEmbeddedUrls(Object? node, String path, List<ConfigIssue> issues) {
  if (node is Map) {
    for (final entry in node.entries) {
      final key = entry.key;
      _checkEmbeddedUrls(
          entry.value, '$path.${key is String ? key : '?'}', issues);
    }
    return;
  }
  if (node is List) {
    for (var i = 0; i < node.length; i++) {
      _checkEmbeddedUrls(node[i], '$path[$i]', issues);
    }
    return;
  }
  if (node is! String) return;
  final value = node.trim();
  // A URL scheme is case-insensitive and Dart lower-cases it when parsing
  // (`Uri.parse('HTTP://x').scheme` is `http`), so `HTTP://` reaches the app as
  // cleartext just the same and must be caught here too.
  final scheme = value.toLowerCase();
  if (scheme.startsWith('http://')) {
    issues.add(ConfigIssue.error(
        'url_insecure',
        '"$path" must be an https:// URL. The app forbids cleartext traffic '
            '(D-026), so an http host cannot be reached from a release build at '
            'all',
        field: path));
    return;
  }
  if (scheme.startsWith('https://')) _checkWebUrl(value, path, issues);
}

/// Checks a URL the build embeds (the API base, the vendor portal, the news
/// feed): an absolute `https://` URL with an ASCII host name, an optional valid
/// port, no user name or password, no whitespace or control character and no
/// fragment, and no credential in the query. [allowQuery] is false for a base
/// URL that endpoints are appended to. An empty [value] means "not set" (the
/// reader already reported a required field that is missing). Never throws and
/// never echoes the value, which may carry a password.
void _checkWebUrl(String value, String field, List<ConfigIssue> issues,
    {bool allowQuery = true}) {
  if (value.isEmpty) return;
  void bad(String code, String why) =>
      issues.add(ConfigIssue.error(code, '"$field" $why', field: field));
  const shape = 'must be an absolute https:// URL with a host name, without '
      'a user name or password, spaces, backslash or #fragment';
  if (_urlForbiddenChar.hasMatch(value) ||
      value.contains('#') ||
      !value.startsWith('https://')) {
    return bad('url_invalid', shape);
  }
  // The authority as written (Uri drops an empty "@" or a bare ":").
  final afterScheme = value.substring('https://'.length);
  final cut = afterScheme.indexOf(RegExp(r'[/?]'));
  final authority = cut < 0 ? afterScheme : afterScheme.substring(0, cut);
  final uri = Uri.tryParse(value);
  if (uri == null ||
      uri.scheme != 'https' ||
      authority.contains('@') ||
      authority.endsWith(':') ||
      !_dnsHost.hasMatch(uri.host) ||
      uri.userInfo.isNotEmpty ||
      uri.hasFragment ||
      (uri.hasPort && (uri.port < 1 || uri.port > 65535))) {
    return bad('url_invalid', shape);
  }
  if (!allowQuery && (uri.hasQuery || value.contains('?'))) {
    return bad('url_invalid', 'must not carry a query string');
  }
  if (uri.hasQuery) {
    for (final pair in uri.query.split('&')) {
      var name = pair.split('=').first;
      try {
        name = Uri.decodeQueryComponent(name);
      } on FormatException {
        // keep the raw name
      }
      final normal = name.toLowerCase().replaceAll(RegExp(r'[-_.]'), '');
      if (_credentialQueryNames.contains(normal)) {
        return bad('url_credentials',
            'carries a credential in its query string; the URL ships inside the app');
      }
    }
  }
}

/// A bundle-relative path: forward slashes, no `..`, no absolute prefix.
bool _safeRelative(String path, String field, List<ConfigIssue> issues) {
  if (path.isEmpty) return false; // already reported as missing
  if (path.startsWith('/') ||
      path.contains('\\') ||
      path.split('/').contains('..') ||
      !_safePath.hasMatch(path)) {
    issues.add(ConfigIssue.error('bundle_path_unsafe',
        'must be a relative path inside the asset bundle (no "..", no absolute path)',
        field: field));
    return false;
  }
  return true;
}

/// The deepest nesting a real manifest has is a handful of levels (the
/// `runtime` document is the deepest, around six); beyond this it is hostile or
/// broken, and the recursive walks below would overflow the stack.
const int _maxManifestDepth = 64;

/// True when [root] nests deeper than [limit] levels. Iterative on purpose.
bool _exceedsDepth(Object? root, int limit) {
  final stack = <(Object?, int)>[(root, 1)];
  while (stack.isNotEmpty) {
    final (node, depth) = stack.removeLast();
    if (depth > limit) {
      return true;
    }
    if (node is Map) {
      for (final v in node.values) {
        if (v is Map || v is List) stack.add((v, depth + 1));
      }
    } else if (node is List) {
      for (final v in node) {
        if (v is Map || v is List) stack.add((v, depth + 1));
      }
    }
  }
  return false;
}

/// True when any object inside [root] has a key that is not a string. Iterative
/// like [_exceedsDepth].
bool _hasNonStringKey(Object? root) {
  final stack = <Object?>[root];
  while (stack.isNotEmpty) {
    final node = stack.removeLast();
    if (node is Map) {
      for (final e in node.entries) {
        if (e.key is! String) return true;
        final v = e.value;
        if (v is Map || v is List) stack.add(v);
      }
    } else if (node is List) {
      for (final v in node) {
        if (v is Map || v is List) stack.add(v);
      }
    }
  }
  return false;
}

/// The largest integer a manifest (and so a canonical document) may hold: 2^53.
const int maxCanonicalInteger = 9007199254740992;

/// Refuses every number in [root] that is not an integer of at most 2^53 in
/// magnitude (see `canonicalJson` for why): the runtime and publishing subtrees
/// are open documents, and a fraction, `2.0`, `1e21`, `-0.0`, a float read from
/// `9223372036854775808` or an infinity (`1e999`) would otherwise be rewritten
/// or crash the encoder. The first ten are listed, with their field path.
void _checkNumbers(Object? root, List<ConfigIssue> issues) {
  const maxListed = 10;
  var listed = 0;
  var more = false;
  bool supported(num n) =>
      n is int && n >= -maxCanonicalInteger && n <= maxCanonicalInteger;
  void report(String path) {
    if (listed >= maxListed) {
      more = true;
      return;
    }
    listed++;
    issues.add(ConfigIssue.error(
        'manifest_number_unsupported',
        '"$path" is a number a manifest cannot carry: only integers of at most '
            '2^53 in magnitude are allowed (no fractions, exponents or infinities)',
        field: path));
  }

  // Containers only: a leaf is checked while its parent is walked, and its
  // path is built only when it is reported.
  final stack = <(Object, String)>[(root as Object, '')];
  while (stack.isNotEmpty) {
    final (node, path) = stack.removeLast();
    final children = <(Object, String)>[];
    if (node is Map) {
      for (final e in node.entries) {
        final v = e.value;
        if (v is num) {
          if (!supported(v)) report(_joinPath(path, e.key as String));
        } else if (v is Map || v is List) {
          children.add((v as Object, _joinPath(path, e.key as String)));
        }
      }
    } else if (node is List) {
      for (var i = 0; i < node.length; i++) {
        final v = node[i];
        if (v is num) {
          if (!supported(v)) report('$path[$i]');
        } else if (v is Map || v is List) {
          children.add((v as Object, '$path[$i]'));
        }
      }
    }
    stack.addAll(children.reversed);
  }
  if (more) {
    issues.add(const ConfigIssue.error('manifest_number_unsupported',
        'further numbers of this kind exist; only the first ten are listed'));
  }
}

/// True when [value] holds a character that cannot be written into an XML or
/// plist file: a control character other than tab and line feed, a lone
/// surrogate, or U+FFFE/U+FFFF.
bool _hasUnwritableCharacter(String value) {
  for (final unit in value.codeUnits) {
    if (unit == 0x9 || unit == 0xA) continue;
    if (unit < 0x20 || unit == 0xFFFE || unit == 0xFFFF) return true;
  }
  // Lone surrogates: runes re-pairs valid pairs, so check what is left.
  for (final r in value.runes) {
    if (r >= 0xD800 && r <= 0xDFFF) return true;
  }
  return false;
}

bool _hasVariableReference(String value) =>
    value.contains(r'$(') || value.contains(r'${');

/// True when [value] holds any C0 control character or DEL. Stricter than
/// [_hasUnwritableCharacter], which allows tab and line feed: an iOS permission
/// purpose string is one sentence that is also written into an Apple `.strings`
/// file, where a raw line break ends the entry.
bool _hasControlCharacter(String value) {
  for (final unit in value.codeUnits) {
    if (unit < 0x20 || unit == 0x7f) return true;
  }
  return false;
}

/// `ios.usage_descriptions`: a fixed set of permission slots
/// (`iosUsageDescriptionSlots`), each either one sentence or one sentence per
/// locale. Every problem is its own coded issue with the field path, so a
/// producer can show them all at once; a slot the merchant does not name keeps
/// the template's own sentence and is not an issue.
Map<String, ManifestUsageDescription> _usageDescriptions(
    _Obj? ios, List<ConfigIssue> issues) {
  const empty = <String, ManifestUsageDescription>{};
  final obj = ios?.obj('usage_descriptions');
  if (obj == null) {
    return empty;
  }
  final slots = obj.keys.toList()..sort();
  if (slots.isEmpty) {
    issues.add(ConfigIssue.error(
        'ios_usage_descriptions_empty',
        '"${obj.path}" must name at least one permission slot (known: '
            '${iosUsageDescriptionSlots.keys.join(', ')}) or be left out',
        field: obj.path));
    return empty;
  }
  final out = <String, ManifestUsageDescription>{};
  for (final slot in slots) {
    final field = _joinPath(obj.path, slot);
    if (!iosUsageDescriptionSlots.containsKey(slot)) {
      issues.add(ConfigIssue.error(
          'ios_usage_slot_unknown',
          '"$field" is not an iOS permission slot (known: '
              '${iosUsageDescriptionSlots.keys.join(', ')})',
          field: field));
      continue;
    }
    final raw = obj.take(slot);
    if (raw is String) {
      final text = _purposeText(obj, slot, issues);
      if (text != null) {
        out[slot] = ManifestUsageDescription.plain(text);
      }
      continue;
    }
    if (raw is! Map) {
      issues.add(ConfigIssue.error('wrong_type',
          '"$field" must be a sentence, or an object of locale -> sentence',
          field: field));
      continue;
    }
    final texts = _localizedPurposeTexts(obj.obj(slot)!, issues);
    if (texts != null) {
      out[slot] = ManifestUsageDescription.localized(texts);
    }
  }
  return Map<String, ManifestUsageDescription>.unmodifiable(out);
}

/// The locale -> sentence map of one slot, sorted by locale, or null when
/// anything about it was reported.
Map<String, String>? _localizedPurposeTexts(
    _Obj slot, List<ConfigIssue> issues) {
  final locales = slot.keys.toList()..sort();
  if (locales.isEmpty) {
    issues.add(ConfigIssue.error(
        'ios_usage_descriptions_empty',
        '"${slot.path}" must name at least one locale, or be one sentence for '
            'every language',
        field: slot.path));
    return null;
  }
  if (locales.length > iosUsageDescriptionMaxLocales) {
    issues.add(ConfigIssue.error('ios_usage_locale_count',
        '"${slot.path}" has more than $iosUsageDescriptionMaxLocales locales',
        field: slot.path));
    return null;
  }
  final texts = <String, String>{};
  var ok = true;
  for (final locale in locales) {
    if (!iosUsageDescriptionLocalePattern.hasMatch(locale)) {
      final field = _joinPath(slot.path, locale);
      issues.add(ConfigIssue.error(
          'ios_usage_locale_invalid',
          '"$field" must be a lower-case language code, optionally with an '
              'upper-case region ("ar", "en", "pt-BR")',
          field: field));
      ok = false;
      continue;
    }
    final text = _purposeText(slot, locale, issues);
    if (text == null) {
      ok = false;
      continue;
    }
    texts[locale] = text;
  }
  return ok ? Map<String, String>.unmodifiable(texts) : null;
}

/// One purpose string of [owner]: non-empty, at most
/// [iosUsageDescriptionMaxLength] characters, no control character, no build
/// variable reference. Null when it was reported.
String? _purposeText(_Obj owner, String key, List<ConfigIssue> issues) {
  final text = owner.string(key, min: 1, max: iosUsageDescriptionMaxLength);
  if (text == null) {
    return null;
  }
  if (_hasControlCharacter(text)) {
    final field = _joinPath(owner.path, key);
    issues.add(ConfigIssue.error('value_invalid_characters',
        '"$field" must be one line: it contains a control character',
        field: field));
    return null;
  }
  return text;
}

/// [path] plus one more key. The key is input text for every key the schema does
/// not declare, so it goes through [safeEcho] (a declared key is short and plain
/// and comes out unchanged); a very deep path keeps its tail.
String _joinPath(String path, String key) {
  final joined = path.isEmpty ? safeEcho(key) : '$path.${safeEcho(key)}';
  const limit = 120;
  final runes = joined.runes;
  return runes.length <= limit
      ? joined
      : '…${String.fromCharCodes(runes.skip(runes.length - limit + 1))}';
}

/// Refuses key names that ask for secret material and values that look like
/// secret material, wherever they appear. The `publishing` subtree is checked
/// by the publishing-identity validator instead (it legitimately holds
/// `secret:<name>` references to keystores).
void _scanForbidden(Object? node, String path, List<ConfigIssue> issues) {
  if (node is String) {
    if (looksLikeSecretValue(node)) {
      issues.add(ConfigIssue.error('manifest_secret_value',
          '"$path" holds what looks like secret material (key, token or encoded file); it never belongs in a manifest',
          field: path));
    }
  } else if (node is Map) {
    node.forEach((k, v) {
      final key = k.toString();
      final child = _joinPath(path, key);
      if (path.isEmpty && key == 'publishing') return;
      if (_forbiddenKeyName.hasMatch(key)) {
        issues.add(ConfigIssue.error('manifest_secret_field',
            '"$child" looks like secret material; the manifest holds identifiers and public client configuration only',
            field: child));
      }
      _scanForbidden(v, child, issues);
    });
  } else if (node is List) {
    for (var i = 0; i < node.length; i++) {
      _scanForbidden(node[i], '$path[$i]', issues);
    }
  }
}

/// A typed reader over one JSON object that reports wrong types, missing
/// required fields and unknown keys.
class _Obj {
  _Obj(this._map, this._path, this._issues);
  final Map<String, Object?> _map;
  final String _path;
  final List<ConfigIssue> _issues;
  final Set<String> _taken = <String>{};

  Iterable<String> get keys => _map.keys;
  bool has(String key) => _map.containsKey(key);

  /// The field path of this object itself, for an issue a caller reports.
  String get path => _path;

  // A key the reader did not declare comes from the input: capped and
  // redacted before it can reach a message or a field.
  String _at(String key) => _joinPath(_path, key);

  Object? take(String key) {
    _taken.add(key);
    return _map[key];
  }

  /// A key an owner decision retired. It is read so that a manifest written
  /// before the decision still validates, it is reported as a warning, and
  /// its value reaches nothing.
  ///
  /// Both halves matter: refusing the key would invalidate documents that were
  /// correct when they were written, and accepting it silently would let a
  /// producer believe a setting is in effect when the feature behind it is
  /// gone.
  void retired(String key, String decision, String why) {
    if (!_map.containsKey(key)) return;
    take(key);
    _issues.add(ConfigIssue.warning(
        'field_retired',
        '"${_at(key)}" is retired ($decision: $why) and reaches nothing; '
            'remove it from the manifest',
        field: _at(key)));
  }

  _Obj? obj(String key, {bool required = false}) {
    final raw = take(key);
    if (raw == null) {
      if (required) {
        _issues.add(ConfigIssue.error(
            'missing_required', '"${_at(key)}" is required',
            field: _at(key)));
      }
      return null;
    }
    if (raw is! Map) {
      _issues.add(ConfigIssue.error(
          'wrong_type', '"${_at(key)}" must be an object',
          field: _at(key)));
      return null;
    }
    return _Obj(Map<String, Object?>.from(raw), _at(key), _issues);
  }

  /// A string field. [noVariableRefs] (on unless a field says otherwise)
  /// refuses `$(` and `${`: a manifest string can reach an Info.plist, an
  /// AndroidManifest, a resource file or an xcconfig, where Xcode and Gradle's
  /// manifest merger would expand it, so no manifest text may carry one.
  String? string(String key,
      {bool required = false,
      int? min,
      int? max,
      RegExp? pattern,
      bool noVariableRefs = true,
      String code = 'value_invalid'}) {
    final raw = take(key);
    if (raw == null) {
      if (required) {
        _issues.add(ConfigIssue.error(
            'missing_required', '"${_at(key)}" is required',
            field: _at(key)));
      }
      return null;
    }
    if (raw is! String) {
      _issues.add(ConfigIssue.error(
          'wrong_type', '"${_at(key)}" must be a string',
          field: _at(key)));
      return null;
    }
    final value = raw.trim();
    if (_hasUnwritableCharacter(value)) {
      _issues.add(ConfigIssue.error('value_invalid_characters',
          '"${_at(key)}" contains a control or invalid character',
          field: _at(key)));
      return null;
    }
    if (noVariableRefs && _hasVariableReference(value)) {
      _issues.add(ConfigIssue.error('value_has_variable_reference',
          '"${_at(key)}" must not contain \$( or \${ (build tools would expand it)',
          field: _at(key)));
      return null;
    }
    if (required && value.isEmpty) {
      _issues.add(ConfigIssue.error(
          'missing_required', '"${_at(key)}" must not be empty',
          field: _at(key)));
      return null;
    }
    if (min != null && value.length < min ||
        max != null && value.length > max) {
      _issues.add(ConfigIssue.error('value_length',
          '"${_at(key)}" must be ${min ?? 0}-${max ?? '∞'} characters',
          field: _at(key)));
      return null;
    }
    if (pattern != null && value.isNotEmpty && !pattern.hasMatch(value)) {
      _issues.add(ConfigIssue.error(code, '"${_at(key)}" is not well-formed',
          field: _at(key)));
      return null;
    }
    return value;
  }

  int? integer(String key, {bool required = false, int? min, int? max}) {
    final raw = take(key);
    if (raw == null) {
      if (required) {
        _issues.add(ConfigIssue.error(
            'missing_required', '"${_at(key)}" is required',
            field: _at(key)));
      }
      return null;
    }
    if (raw is! int) {
      _issues.add(ConfigIssue.error(
          'wrong_type', '"${_at(key)}" must be an integer',
          field: _at(key)));
      return null;
    }
    if (min != null && raw < min || max != null && raw > max) {
      _issues.add(ConfigIssue.error('value_range',
          '"${_at(key)}" must be ${min != null ? '>= $min' : ''}${min != null && max != null ? ' and ' : ''}${max != null ? '<= $max' : ''}',
          field: _at(key)));
      return null;
    }
    return raw;
  }

  bool? boolean(String key) {
    final raw = take(key);
    if (raw == null) return null;
    if (raw is! bool) {
      _issues.add(ConfigIssue.error(
          'wrong_type', '"${_at(key)}" must be true or false',
          field: _at(key)));
      return null;
    }
    return raw;
  }

  List<String>? stringList(String key,
      {int maxItems = 50, bool noVariableRefs = true}) {
    final raw = take(key);
    if (raw == null) return null;
    if (raw is! List || raw.any((e) => e is! String)) {
      _issues.add(ConfigIssue.error(
          'wrong_type', '"${_at(key)}" must be a list of strings',
          field: _at(key)));
      return null;
    }
    if (raw.length > maxItems) {
      _issues.add(ConfigIssue.error(
          'value_length', '"${_at(key)}" has more than $maxItems entries',
          field: _at(key)));
      return null;
    }
    final entries = raw.cast<String>().map((e) => e.trim()).toList();
    if (entries.any(_hasUnwritableCharacter)) {
      _issues.add(ConfigIssue.error('value_invalid_characters',
          '"${_at(key)}" contains a control or invalid character',
          field: _at(key)));
      return null;
    }
    if (noVariableRefs) {
      var found = false;
      for (var i = 0; i < entries.length; i++) {
        if (_hasVariableReference(entries[i])) {
          found = true;
          _issues.add(ConfigIssue.error('value_has_variable_reference',
              '"${_at(key)}[$i]" must not contain \$( or \${ (build tools would expand it)',
              field: '${_at(key)}[$i]'));
        }
      }
      if (found) return null;
    }
    return List<String>.unmodifiable(entries);
  }

  /// Reports every key nobody read (documentation keys such as `$comment` are
  /// ignored).
  void done() {
    for (final key in _map.keys) {
      if (_taken.contains(key) || key == r'$comment') continue;
      _issues.add(ConfigIssue.error('unknown_key',
          '"${_at(key)}" is not a field of the merchant manifest',
          field: _at(key)));
    }
  }
}
