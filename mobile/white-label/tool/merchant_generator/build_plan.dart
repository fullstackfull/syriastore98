import 'dart:convert';

import 'package:syriapharmacy/core/config/build_config_validator.dart'
    show buildDefineKeys;
import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/config/feature_capabilities.dart';
import 'package:syriapharmacy/core/config/platform_configuration.dart';
import 'package:syriapharmacy/core/firebase/firebase_client_config.dart';
import 'package:syriapharmacy/core/firebase/merchant_build_check.dart';

import 'manifest.dart';
import 'package:syriapharmacy/core/config/bundled_fonts.dart';

/// Everything the generator needs to write, derived from a validated manifest
/// and its asset bundle, plus every issue found while deriving it.
class MerchantBuildPlan {
  const MerchantBuildPlan({
    required this.manifest,
    required this.defines,
    required this.androidClientJson,
    required this.iosClientPlist,
    required this.runtimeDocument,
    required this.issues,
  });

  final MerchantManifest manifest;

  /// The contents of `white_label/merchant.defines.json`.
  final Map<String, Object?> defines;

  final String androidClientJson;
  final String iosClientPlist;

  /// The runtime document written to `assets/config/merchant.json`.
  final Map<String, Object?> runtimeDocument;

  final List<ConfigIssue> issues;
  bool get ok => !issues.hasErrors;
}

/// Where the runtime document is bundled in a generated source tree.
const String bundledRuntimeConfigAsset = 'assets/config/merchant.json';

/// Derives the build plan and runs EVERY release rule on it: the same checks a
/// merchant pipeline runs with `tool/validate_build_config.dart --release
/// --strict`, so a generated tree is already a valid release input.
///
/// [bundle] maps bundle-relative paths to bytes.
MerchantBuildPlan planMerchantBuild(
  MerchantManifest manifest,
  Map<String, List<int>> bundle,
) {
  final issues = <ConfigIssue>[];

  String? text(String path, String field) {
    final bytes = bundle[path];
    if (bytes == null) {
      issues.add(ConfigIssue.error(
          'bundle_file_missing', 'the asset bundle has no "$path"',
          field: field));
      return null;
    }
    try {
      return utf8.decode(bytes);
    } on FormatException {
      issues.add(ConfigIssue.error(
          'bundle_file_unreadable', '"$path" is not UTF-8 text',
          field: field));
      return null;
    }
  }

  final androidJson =
      text(manifest.androidClientFile, 'firebase.android_client_file');
  final iosPlist = text(manifest.iosClientFile, 'firebase.ios_client_file');

  // Firebase values come from the merchant's own files, so the defines and the
  // native files cannot disagree (and the cross-check below proves it).
  FirebaseAppRegistration? androidReg;
  FirebaseAppRegistration? iosReg;
  if (androidJson != null) {
    for (final r in parseGoogleServicesJson(androidJson).registrations) {
      if (r.applicationId == manifest.android.applicationId) androidReg = r;
    }
  }
  if (iosPlist != null) {
    for (final r in parseGoogleServiceInfoPlist(iosPlist).registrations) {
      if (r.applicationId == manifest.ios.bundleId) iosReg = r;
    }
  }
  final firstHost =
      manifest.deepLinkHosts.isEmpty ? '' : manifest.deepLinkHosts.first;

  final defines = <String, Object?>{
    'APP_ENV': 'production',
    'APP_NAME': manifest.app.name,
    'APP_SLOGAN': manifest.app.slogan,
    'APP_VERSION': manifest.app.version,
    'API_BASE_URL': manifest.apiBaseUrl,
    'GOOGLE_SERVER_CLIENT_ID': manifest.googleServerClientId,
    'PUSH_TOPIC': manifest.broadcastTopic,
    'STORE_KEY': manifest.storeKey,
    'ANDROID_APPLICATION_ID': manifest.android.applicationId,
    'IOS_BUNDLE_ID': manifest.ios.bundleId,
    'DEEP_LINK_HOST': firstHost,
    'URL_SCHEME': manifest.urlScheme,
    'MERCHANT_CONFIG_ASSET': bundledRuntimeConfigAsset,
    'LAUNCH_WORDMARK': manifest.app.launchWordmark,
    'VENDOR_PORTAL_URL': manifest.vendorPortal?.registrationUrl ?? '',
    'VENDOR_APP_ANDROID_PACKAGE': manifest.vendorPortal?.androidPackage ?? '',
    'VENDOR_APP_SCHEME': manifest.vendorPortal?.appScheme ?? '',
    // Capabilities the merchant opted into. The app shows the Apple button,
    // asks for App Tracking Transparency and starts Meta event logging only
    // when the matching define is 'true'.
    'APPLE_SIGN_IN_ENABLED': '${manifest.appleSignIn}',
    'ATT_REQUEST_ENABLED':
        '${manifest.ios.trackingUsageDescription.isNotEmpty}',
    'META_TRACKING_ENABLED':
        '${manifest.facebook != null && manifest.facebook!.autoLogAppEvents}',
    // The app passes this to the Meta SDK as well, so a manifest that says
    // false is not overridden at launch (second review 18, 24).
    'META_ADVERTISER_ID_ENABLED':
        '${manifest.facebook?.advertiserIdCollection ?? false}',
    if (manifest.launchBackground.isNotEmpty)
      'LAUNCH_BACKGROUND': manifest.launchBackground,
    if (manifest.channelId.isNotEmpty)
      'NOTIFICATION_CHANNEL_ID': manifest.channelId,
    if (manifest.channelName.isNotEmpty)
      'NOTIFICATION_CHANNEL_NAME': manifest.channelName,
    'FIREBASE_PROJECT_ID': androidReg?.projectId ?? iosReg?.projectId ?? '',
    'FIREBASE_MESSAGING_SENDER_ID':
        androidReg?.projectNumber ?? iosReg?.projectNumber ?? '',
    'FIREBASE_STORAGE_BUCKET':
        androidReg?.storageBucket ?? iosReg?.storageBucket ?? '',
    'FIREBASE_ANDROID_APP_ID': androidReg?.appId ?? '',
    'FIREBASE_ANDROID_API_KEY': androidReg?.apiKey ?? '',
    'FIREBASE_ANDROID_CLIENT_ID': '',
    'FIREBASE_IOS_APP_ID': iosReg?.appId ?? '',
    'FIREBASE_IOS_API_KEY': iosReg?.apiKey ?? '',
    'FIREBASE_IOS_CLIENT_ID': iosReg != null && iosReg.oauthClientIds.isNotEmpty
        ? iosReg.oauthClientIds.first
        : '',
  };
  // The aps-environment entitlement is written from ios.push_environment while
  // the release gate validates publishing.ios.push_environment: they must say
  // the same thing.
  final publishingIos = manifest.publishing['ios'];
  final publishedPush =
      publishingIos is Map ? publishingIos['push_environment'] : null;
  if (publishedPush is String &&
      publishedPush != manifest.ios.pushEnvironment) {
    issues.add(const ConfigIssue.error(
        'push_environment_mismatch',
        'ios.push_environment (the aps-environment entitlement) differs from '
            'publishing.ios.push_environment (the store build check)',
        field: 'ios.push_environment'));
  }
  // An export is a store build, so its entitlement is production whatever the
  // publishing record says (or leaves out): a development entitlement in a
  // build that goes to TestFlight or the App Store never receives pushes.
  if (manifest.ios.pushEnvironment != 'production') {
    issues.add(const ConfigIssue.error(
        'push_environment_not_production',
        'ios.push_environment must be "production" for an export: it becomes '
            'the aps-environment entitlement of a store build',
        field: 'ios.push_environment'));
  }
  // Apple's review rules ask for an equivalent privacy-preserving option when
  // another third-party sign-in is offered. This cannot be decided here (a
  // merchant may rely on another equivalent), so it is a recommendation. Only
  // Google counts: the app draws no Facebook sign-in button (that code is
  // compiled out), so a `sign_in.facebook` block only configures the Meta SDK.
  if (!manifest.appleSignIn && manifest.googleServerClientId.isNotEmpty) {
    issues.add(const ConfigIssue.warning(
        'apple_sign_in_recommended',
        'Google sign-in is offered without Sign in with Apple; the App Store '
            'review rules require an equivalent option for iOS apps '
            '(sign_in.apple.enabled)',
        field: 'sign_in.apple.enabled'));
  }
  for (final key in defines.keys) {
    // A define the app does not know would silently change nothing.
    if (!buildDefineKeys.contains(key)) {
      issues.add(ConfigIssue.error('define_unknown_to_template',
          'the generator produced "$key", which this template does not read',
          field: key));
    }
  }

  // The release gate: defines, Firebase files, publishing identity, store key,
  // pubspec version.
  final check = checkMerchantBuild(
    defines: defines,
    release: true,
    requireStoreKey: true,
    requireFirebaseFiles: true,
    requirePublishingIdentity: true,
    pubspecVersion: manifest.app.version,
    requirePubspecVersion: true,
    androidGoogleServicesJson: androidJson,
    iosGoogleServiceInfoPlist: iosPlist,
    publishingIdentityJson: jsonEncode(manifest.publishing),
  );
  issues.addAll(check.issues);

  // Every deep-link host, not only the first the define carries.
  for (var i = 0; i < manifest.deepLinkHosts.length; i++) {
    final host = manifest.deepLinkHosts[i];
    final hostIssues = PlatformConfiguration(
      androidApplicationId: manifest.android.applicationId,
      iosBundleId: manifest.ios.bundleId,
      firebaseProjectId: androidReg?.projectId ?? 'placeholder-project',
      deepLinkHost: host,
      urlScheme: manifest.urlScheme,
    ).validate(production: true).where((x) => x.field == 'deepLinkHost');
    for (final x in hostIssues) {
      issues.add(ConfigIssue(x.severity, x.code, x.message,
          field: 'links.deep_link_hosts[$i]'));
    }
  }

  final runtime = _runtimeDocument(manifest, issues);
  return MerchantBuildPlan(
    manifest: manifest,
    defines: defines,
    androidClientJson: androidJson ?? '',
    iosClientPlist: iosPlist ?? '',
    runtimeDocument: runtime,
    issues: issues,
  );
}

Map<String, Object?> _runtimeDocument(
    MerchantManifest m, List<ConfigIssue> issues) {
  final given = m.runtime;
  if (given == null) {
    return <String, Object?>{
      'schema_version': 1,
      'store': <String, Object?>{'key': m.storeKey, 'display_name': m.app.name},
      'api': <String, Object?>{'base_url': m.apiBaseUrl},
    };
  }
  issues.addAll(validateRuntimeDocument(given,
      storeKey: m.storeKey, apiBaseUrl: m.apiBaseUrl));
  return _withoutRetiredFeatures(given);
}

/// A manifest may carry a retired capability key so that documents written
/// before the decision stay valid (D-044), but the generated runtime document
/// does not: an export would otherwise ship configuration for something the
/// app does not have, and the next reader would have to work out which of the
/// two it was looking at. The key is already reported
/// (`runtime_feature_retired_ignored`), so dropping it here is not silent.
Map<String, Object?> _withoutRetiredFeatures(Map<String, Object?> given) {
  final features = given['features'];
  if (features is! Map) return given;
  final live = <String, Object?>{};
  features.forEach((k, v) {
    if (!retiredFeatureKeys.containsKey(normaliseFeatureKey('$k'))) {
      live['$k'] = v;
    }
  });
  if (live.length == features.length) return given;
  // Replacing an existing key keeps its position in a LinkedHashMap, so the
  // document's key order — and every hash derived from it — is unchanged.
  return <String, Object?>{...given, 'features': live};
}

const Set<String> _runtimeKeys = <String>{
  r'$comment',
  'schema_version',
  'store',
  'api',
  'branding',
  'locales',
  'currencies',
  'contact',
  'social_links',
  'features',
  'revision',
};

final RegExp _hex = RegExp(r'^#[0-9A-Fa-f]{6}$');

/// Structural checks of an embedded runtime document in pure Dart (the full
/// semantic validation, `MerchantRuntimeConfig.validate`, needs the Flutter
/// engine and runs in the generator's test suite for the synthetic merchants).
List<ConfigIssue> validateRuntimeDocument(
  Map<String, Object?> doc, {
  required String storeKey,
  required String apiBaseUrl,
}) {
  final issues = <ConfigIssue>[];
  void err(String code, String message, String field) =>
      issues.add(ConfigIssue.error(code, message, field: 'runtime.$field'));

  for (final key in doc.keys) {
    if (!_runtimeKeys.contains(key)) {
      err('runtime_unknown_key',
          '"runtime.$key" is not a field of the runtime document', key);
    }
  }
  if (doc['schema_version'] != 1) {
    err('runtime_schema_unsupported', 'only "schema_version": 1 is understood',
        'schema_version');
  }
  Map<String, Object?> map(String key) {
    final v = doc[key];
    return v is Map ? Map<String, Object?>.from(v) : <String, Object?>{};
  }

  final store = map('store');
  if (store['key'] != storeKey) {
    err(
        'runtime_store_key_mismatch',
        'runtime.store.key must equal the manifest\'s store.key (one store, one document)',
        'store.key');
  }
  final name = store['display_name'];
  if (name is! String || name.trim().isEmpty) {
    err('runtime_display_name_missing',
        'runtime.store.display_name is required', 'store.display_name');
  }
  final api = map('api');
  if (api.containsKey('base_url') && api['base_url'] != apiBaseUrl) {
    err(
        'runtime_api_base_url_mismatch',
        'runtime.api.base_url must equal the manifest\'s api.base_url',
        'api.base_url');
  }
  final minVersion = api['min_app_version'];
  if (minVersion != null &&
      (minVersion is! String ||
          !RegExp(r'^\d+\.\d+\.\d+$').hasMatch(minVersion))) {
    err('runtime_min_app_version_invalid',
        'api.min_app_version must be MAJOR.MINOR.PATCH', 'api.min_app_version');
  }
  final branding = map('branding');
  // BR-11: a font is an asset of the app, so only a family the template
  // carries can be selected; a name it does not carry would leave the shopper
  // with the platform font.
  final family = branding['font_family'];
  if (family != null &&
      (family is! String || !BundledFonts.families.contains(family))) {
    err(
        'runtime_font_unsupported',
        'branding.font_family must be one of the bundled families '
            '(${BundledFonts.families.toList()..sort()})',
        'branding.font_family');
  }
  for (final key in ['primary_color', 'secondary_color']) {
    final v = branding[key];
    if (v != null && (v is! String || !_hex.hasMatch(v))) {
      err('runtime_color_invalid', 'branding.$key must be #RRGGBB',
          'branding.$key');
    }
  }
  void defaultInSupported(String section, String list, String defaultKey) {
    final s = map(section);
    final supported = s[list];
    final codes = supported is List
        ? [
            for (final e in supported)
              if (e is Map) e['code']
          ]
        : const <Object?>[];
    final def = s[defaultKey];
    if (def != null &&
        !codes
            .map((c) => c.toString().toLowerCase())
            .contains(def.toString().toLowerCase())) {
      err(
          'runtime_${section}_default_unsupported',
          '$section.$defaultKey "$def" is not among the supported entries',
          '$section.$defaultKey');
    }
  }

  defaultInSupported('locales', 'supported', 'default');
  defaultInSupported('currencies', 'supported', 'default');
  final features = map('features');
  features.forEach((k, v) {
    if (v is! bool) {
      err('runtime_feature_not_boolean', 'features.$k must be true or false',
          'features.$k');
    }
    // A key an owner decision retired (`retiredFeatureKeys`) is neither a
    // feature nor a typo. Carrying it disabled is how documents written
    // before the decision stay valid, so that is a warning; asking for it to
    // be ENABLED is refused, because the feature it names is gone and a build
    // cannot deliver it.
    final retiredBy = retiredFeatureKeys[normaliseFeatureKey(k)];
    if (retiredBy != null) {
      if (v == true) {
        err(
            'runtime_feature_retired',
            'features.$k was retired by $retiredBy and cannot be enabled: '
                'the feature it names is not in the app',
            'features.$k');
      } else {
        issues.add(ConfigIssue.warning(
            'runtime_feature_retired_ignored',
            'features.$k was retired by $retiredBy; the key is accepted so '
                'older documents stay valid, and it changes nothing',
            field: 'runtime.features.$k'));
      }
      return;
    }
    // The key matters as much as the value, and it was not checked.
    // `FeatureCapabilities.fromMap` puts a key it does not recognise into
    // `unknownKeys` and leaves every real feature at its default, which is
    // ENABLED — and nothing in this pipeline reads `unknownKeys`. So a
    // merchant who turned a feature off under a typo shipped it on, with no
    // error and no warning. Defines (`define_unknown_to_template`) and fonts
    // (`runtime_font_unsupported`, D-034) are already refused for exactly
    // this reason: a setting that reaches nothing looks like a defect in the
    // app, not a mistake in the manifest.
    if (AppFeature.fromKey(k) == null) {
      err(
          'runtime_feature_unknown',
          'features.$k is not a feature this app knows, so switching it would '
              'change nothing (known keys: ${AppFeature.values.map((f) => f.key).join(', ')})',
          'features.$k');
    }
  });
  return issues;
}
