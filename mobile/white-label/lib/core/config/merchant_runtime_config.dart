import 'dart:ui' show Color;

import 'app_build_config.dart';
import 'app_version.dart';
import 'config_issue.dart';
import 'feature_capabilities.dart';
import 'merchant_typography.dart';

/// Merchant-specific configuration that MAY change without a new build.
///
/// Store Syria will publish this per store. The endpoint does not exist yet
/// and is deliberately not referenced anywhere; what exists today is the
/// typed model, its lenient parser, its validation rules and the fallback
/// that reproduces the current single-shop behaviour. Wire format and field
/// rationale: docs/architecture/CONFIGURATION-CONTRACT.md.
///
/// Nothing in this class is a secret. Payment keys, SMS credentials and
/// Firebase admin material never travel to the app.
class MerchantRuntimeConfig {
  const MerchantRuntimeConfig({
    required this.schemaVersion,
    required this.storeKey,
    required this.storeSlug,
    required this.displayName,
    required this.localizedNames,
    required this.apiBaseUrl,
    required this.minAppVersion,
    required this.branding,
    required this.defaultLanguage,
    required this.languages,
    required this.defaultCurrency,
    required this.currencies,
    required this.contact,
    required this.socialLinks,
    required this.features,
    required this.revision,
    required this.source,
    this.minAppVersionText,
    this.apiBackend,
  });

  /// Highest wire schema this build understands.
  static const int supportedSchemaVersion = 1;

  /// Legacy single-shop behaviour expressed as a runtime config, derived from
  /// the build-time defines so it is correct for any build.
  factory MerchantRuntimeConfig.fallback(AppBuildConfig build) =>
      MerchantRuntimeConfig(
        schemaVersion: supportedSchemaVersion,
        storeKey: build.storeKey,
        storeSlug: '',
        displayName: build.appName,
        localizedNames: const <String, String>{},
        apiBaseUrl: build.apiBaseUrl,
        minAppVersion: null,
        branding: const BrandingTokens(),
        defaultLanguage: 'ar',
        languages: const <LanguageOption>[
          LanguageOption(
              code: 'ar', name: 'Arabic', countryCode: 'SA', rtl: true),
          LanguageOption(
              code: 'en', name: 'English', countryCode: 'US', rtl: false),
        ],
        defaultCurrency: null,
        currencies: const <CurrencyOption>[],
        contact: const ContactInfo(),
        socialLinks: const <String, String>{},
        features: const FeatureCapabilities.all(),
        revision: null,
        source: MerchantConfigOrigin.buildFallback,
      );

  /// Lenient parser: wrong types become defaults and are reported by
  /// [validate], never thrown. A merchant publishing a bad value must not
  /// crash every shopper's app at startup.
  factory MerchantRuntimeConfig.fromJson(
    Map<String, Object?> json, {
    MerchantConfigOrigin source = MerchantConfigOrigin.remote,
  }) {
    final store = _map(json['store']);
    final api = _map(json['api']);
    final locales = _map(json['locales']);
    final currencies = _map(json['currencies']);
    return MerchantRuntimeConfig(
      schemaVersion: _int(json['schema_version']) ?? 0,
      storeKey: _string(store['key']) ?? '',
      storeSlug: _string(store['slug']) ?? '',
      displayName: _string(store['display_name']) ?? '',
      localizedNames: _stringMap(store['display_names']),
      apiBaseUrl: _string(api['base_url']) ?? '',
      minAppVersion: AppVersion.tryParse(_string(api['min_app_version'])),
      minAppVersionText: _string(api['min_app_version']),
      // Phase 07 (Amendment 04): which backend contract the data layer speaks.
      // Absent/legacy => the legacy 6amMart adapters (default, unchanged). Only
      // 'store_syria_v1' selects the Store Syria api/v1 adapters. Manifest-driven,
      // never hard-coded.
      apiBackend: _string(api['backend']),
      branding: BrandingTokens.fromJson(_map(json['branding'])),
      defaultLanguage: _string(locales['default'])?.toLowerCase() ?? '',
      languages: _list(locales['supported'])
          .map(LanguageOption.fromJson)
          .whereType<LanguageOption>()
          .toList(growable: false),
      defaultCurrency: _string(currencies['default'])?.toUpperCase(),
      currencies: _list(currencies['supported'])
          .map(CurrencyOption.fromJson)
          .whereType<CurrencyOption>()
          .toList(growable: false),
      contact: ContactInfo.fromJson(_map(json['contact'])),
      socialLinks: _stringMap(json['social_links']),
      features: FeatureCapabilities.fromMap(_map(json['features'])),
      revision: _string(json['revision']),
      source: source,
    );
  }

  final int schemaVersion;
  final String storeKey;
  final String storeSlug;
  final String displayName;
  final Map<String, String> localizedNames;
  final String apiBaseUrl;

  /// Phase 07 (Amendment 04): the backend contract the data layer speaks,
  /// from the manifest `api.backend`. Null/absent or anything other than
  /// `store_syria_v1` keeps the legacy 6amMart adapters (the default).
  final String? apiBackend;

  /// True only when the merchant document selected the Store Syria `api/v1`
  /// customer contract. Drives which feature adapters the DI container wires;
  /// the legacy adapters stay registered and are the default.
  bool get useStoreSyriaV1 => apiBackend == 'store_syria_v1';

  final AppVersion? minAppVersion;

  /// The `api.min_app_version` text as published, kept so [validate] can say
  /// when it could not be understood (in which case [minAppVersion] is null
  /// and no build is held back: a typo must not lock shoppers out).
  final String? minAppVersionText;
  final BrandingTokens branding;
  final String defaultLanguage;
  final List<LanguageOption> languages;
  final String? defaultCurrency;
  final List<CurrencyOption> currencies;
  final ContactInfo contact;
  final Map<String, String> socialLinks;
  final FeatureCapabilities features;
  final String? revision;
  final MerchantConfigOrigin source;

  /// A copy with the given parts replaced. Only the parts a configuration
  /// layer may complete (see `mergeLegacyShopConfig`) are offered; identity
  /// (store key, API host, schema) is deliberately not.
  MerchantRuntimeConfig copyWith({
    String? displayName,
    AppVersion? minAppVersion,
    String? minAppVersionText,
    BrandingTokens? branding,
    String? defaultCurrency,
    List<CurrencyOption>? currencies,
    ContactInfo? contact,
    FeatureCapabilities? features,
  }) =>
      MerchantRuntimeConfig(
        schemaVersion: schemaVersion,
        storeKey: storeKey,
        storeSlug: storeSlug,
        displayName: displayName ?? this.displayName,
        localizedNames: localizedNames,
        apiBaseUrl: apiBaseUrl,
        minAppVersion: minAppVersion ?? this.minAppVersion,
        minAppVersionText: minAppVersionText ?? this.minAppVersionText,
        branding: branding ?? this.branding,
        defaultLanguage: defaultLanguage,
        languages: languages,
        defaultCurrency: defaultCurrency ?? this.defaultCurrency,
        currencies: currencies ?? this.currencies,
        contact: contact ?? this.contact,
        socialLinks: socialLinks,
        features: features ?? this.features,
        revision: revision,
        source: source,
        apiBackend: apiBackend,
      );

  String nameFor(String languageCode) =>
      localizedNames[languageCode] ?? displayName;

  /// Whether this build is new enough for the merchant's published minimum.
  bool isCompatibleWith(String appVersion) {
    final minimum = minAppVersion;
    final current = AppVersion.tryParse(appVersion);
    if (minimum == null || current == null) return true;
    return current >= minimum;
  }

  List<ConfigIssue> validate({bool requireHttps = true}) {
    final issues = <ConfigIssue>[];
    if (schemaVersion <= 0) {
      issues.add(const ConfigIssue.error('schema_version_missing',
          'schema_version is missing or not a positive integer',
          field: 'schema_version'));
    } else if (schemaVersion > supportedSchemaVersion) {
      issues.add(ConfigIssue.error('schema_version_unsupported',
          'schema_version $schemaVersion is newer than this build supports ($supportedSchemaVersion)',
          field: 'schema_version'));
    }
    if (storeKey.trim().isEmpty) {
      issues.add(const ConfigIssue.error(
          'store_key_missing', 'store.key is empty',
          field: 'store.key'));
    }
    if (displayName.trim().isEmpty) {
      issues.add(const ConfigIssue.error(
          'display_name_missing', 'store.display_name is empty',
          field: 'store.display_name'));
    }
    final uri = Uri.tryParse(apiBaseUrl);
    if (apiBaseUrl.isEmpty ||
        uri == null ||
        !uri.hasScheme ||
        uri.host.isEmpty) {
      issues.add(const ConfigIssue.error(
          'api_base_url_invalid', 'api.base_url is not an absolute URL',
          field: 'api.base_url'));
    } else if (requireHttps && uri.scheme != 'https') {
      issues.add(const ConfigIssue.error(
          'api_base_url_not_https', 'api.base_url must use https',
          field: 'api.base_url'));
    }
    if (apiBaseUrl.endsWith('/')) {
      issues.add(const ConfigIssue.error('api_base_url_trailing_slash',
          'api.base_url must not end with "/": endpoint paths are appended with their own "/"',
          field: 'api.base_url'));
    }
    if (minAppVersionText != null && minAppVersion == null) {
      issues.add(const ConfigIssue.warning('min_app_version_invalid',
          'api.min_app_version is not MAJOR[.MINOR[.PATCH]]; no minimum is enforced',
          field: 'api.min_app_version'));
    }
    if (languages.isEmpty) {
      issues.add(const ConfigIssue.error(
          'languages_missing', 'locales.supported is empty',
          field: 'locales.supported'));
    } else if (!languages.any((l) => l.code == defaultLanguage)) {
      issues.add(ConfigIssue.error('default_language_unsupported',
          'locales.default "$defaultLanguage" is not in locales.supported',
          field: 'locales.default'));
    }
    if (currencies.isNotEmpty &&
        defaultCurrency != null &&
        !currencies.any((c) => c.code == defaultCurrency)) {
      issues.add(ConfigIssue.error('default_currency_unsupported',
          'currencies.default "$defaultCurrency" is not in currencies.supported',
          field: 'currencies.default'));
    }
    if (currencies.isEmpty) {
      issues.add(const ConfigIssue.warning('currencies_missing',
          'no currencies published; prices will use the shop config',
          field: 'currencies.supported'));
    }
    issues.addAll(branding.validate());
    for (final key in features.unknownKeys) {
      issues.add(ConfigIssue.warning('feature_unknown',
          'features.$key is not known to this build and was ignored',
          field: 'features.$key'));
    }
    return issues;
  }

  Map<String, Object?> describe() => <String, Object?>{
        'schemaVersion': schemaVersion,
        'storeKey': storeKey,
        'displayName': displayName,
        'apiBaseUrl': apiBaseUrl,
        'minAppVersion': minAppVersion?.toString(),
        'defaultLanguage': defaultLanguage,
        'languages': languages.map((l) => l.code).toList(),
        'defaultCurrency': defaultCurrency,
        'disabledFeatures': features.disabled.map((f) => f.key).toList(),
        'revision': revision,
        'source': source.name,
      };

  // ---- lenient JSON helpers -------------------------------------------------
  static Map<String, Object?> _map(Object? value) =>
      value is Map ? value.map((k, v) => MapEntry(k.toString(), v)) : const {};
  static List<Object?> _list(Object? value) =>
      value is List ? value : const <Object?>[];
  static String? _string(Object? value) {
    if (value == null) return null;
    if (value is String) return value.trim().isEmpty ? null : value.trim();
    if (value is num || value is bool) return value.toString();
    return null;
  }

  static int? _int(Object? value) {
    if (value is int) return value;
    if (value is num) return value.isFinite ? value.toInt() : null;
    if (value is String) return int.tryParse(value.trim());
    return null;
  }

  static Map<String, String> _stringMap(Object? value) {
    final out = <String, String>{};
    _map(value).forEach((k, v) {
      final s = _string(v);
      if (s != null) out[k] = s;
    });
    return Map.unmodifiable(out);
  }
}

/// Who produced a configuration instance. Precedence for a resolver is
/// remote > cached > bundled > buildFallback.
enum MerchantConfigOrigin { remote, cached, bundled, buildFallback }

class LanguageOption {
  const LanguageOption({
    required this.code,
    required this.name,
    required this.countryCode,
    required this.rtl,
  });

  static LanguageOption? fromJson(Object? raw) {
    if (raw is! Map) return null;
    final code = MerchantRuntimeConfig._string(raw['code'])?.toLowerCase();
    if (code == null) return null;
    return LanguageOption(
      code: code,
      name: MerchantRuntimeConfig._string(raw['name']) ?? code,
      countryCode:
          MerchantRuntimeConfig._string(raw['country'])?.toUpperCase() ?? '',
      rtl: raw['rtl'] == true || const {'ar', 'he', 'fa', 'ur'}.contains(code),
    );
  }

  final String code;
  final String name;
  final String countryCode;
  final bool rtl;
}

class CurrencyOption {
  const CurrencyOption({
    required this.code,
    required this.symbol,
    required this.decimals,
    required this.symbolAfter,
  });

  static CurrencyOption? fromJson(Object? raw) {
    if (raw is! Map) return null;
    final code = MerchantRuntimeConfig._string(raw['code'])?.toUpperCase();
    if (code == null) return null;
    return CurrencyOption(
      code: code,
      symbol: MerchantRuntimeConfig._string(raw['symbol']) ?? code,
      decimals: MerchantRuntimeConfig._int(raw['decimals']) ?? 2,
      symbolAfter: MerchantRuntimeConfig._string(raw['position']) == 'after',
    );
  }

  final String code;
  final String symbol;
  final int decimals;
  final bool symbolAfter;
}

class ContactInfo {
  const ContactInfo({this.email, this.phone, this.whatsapp, this.address});

  factory ContactInfo.fromJson(Map<String, Object?> json) => ContactInfo(
        email: MerchantRuntimeConfig._string(json['email']),
        phone: MerchantRuntimeConfig._string(json['phone']),
        whatsapp: MerchantRuntimeConfig._string(json['whatsapp']),
        address: MerchantRuntimeConfig._string(json['address']),
      );

  final String? email;
  final String? phone;
  final String? whatsapp;
  final String? address;
}

/// Brand tokens a merchant may publish. Colours are optional: when absent the
/// app keeps the colours its shop config / theme already provides.
class BrandingTokens {
  const BrandingTokens({
    this.primaryColor,
    this.secondaryColor,
    this.logoUrl,
    this.darkLogoUrl,
    this.themeMode = 'system',
    this.themeModeConfigured = false,
    this.fontFamily,
    this.invalidColorFields = const <String>[],
  });

  factory BrandingTokens.fromJson(Map<String, Object?> json) {
    final invalid = <String>[];
    Color? parse(String field) {
      final raw = MerchantRuntimeConfig._string(json[field]);
      if (raw == null) return null;
      final color = parseHexColor(raw);
      if (color == null) invalid.add(field);
      return color;
    }

    final rawMode = MerchantRuntimeConfig._string(json['theme_mode']);
    final mode = rawMode ?? 'system';
    return BrandingTokens(
      primaryColor: parse('primary_color'),
      secondaryColor: parse('secondary_color'),
      logoUrl: MerchantRuntimeConfig._string(json['logo_url']),
      darkLogoUrl: MerchantRuntimeConfig._string(json['dark_logo_url']),
      themeMode:
          const {'system', 'light', 'dark'}.contains(mode) ? mode : 'system',
      // Whether the merchant said anything at all. Without this, an absent
      // field would be indistinguishable from a chosen `system`, and every
      // build with no theme_mode would start following the device (BR-4).
      themeModeConfigured: rawMode != null &&
          const {'system', 'light', 'dark'}.contains(rawMode),
      fontFamily: MerchantRuntimeConfig._string(json['font_family']),
      invalidColorFields: List.unmodifiable(invalid),
    );
  }

  final Color? primaryColor;
  final Color? secondaryColor;
  final String? logoUrl;
  final String? darkLogoUrl;

  /// `system` | `light` | `dark`
  final String themeMode;

  /// Whether `theme_mode` was present and readable in the document.
  final bool themeModeConfigured;

  /// The bundled type family this merchant selected, as published (BR-11).
  /// A family the app does not carry is reported by [validate] and ignored by
  /// [MerchantTypography]; a font is an asset, so only a selection among the
  /// bundled families can take effect at runtime.
  final String? fontFamily;
  final List<String> invalidColorFields;

  List<ConfigIssue> validate() => [
        for (final field in invalidColorFields)
          ConfigIssue.warning('branding_color_invalid',
              'branding.$field is not a #RRGGBB / #AARRGGBB colour and was ignored',
              field: 'branding.$field'),
        // A font is an asset: only a family the app carries can be drawn
        // (BR-11), so an unknown name is reported instead of showing the
        // platform font and looking like a defect.
        if (fontFamily != null && !MerchantTypography.isBundled(fontFamily))
          ConfigIssue.warning(
              'branding_font_unsupported',
              'branding.font_family is not one of the families this app '
                  'carries and was ignored',
              field: 'branding.font_family'),
      ];

  /// Accepts `#RGB`, `#RRGGBB`, `#AARRGGBB` (with or without `#`).
  static Color? parseHexColor(String raw) {
    var hex = raw.trim().replaceFirst('#', '').toUpperCase();
    if (!RegExp(r'^[0-9A-F]+$').hasMatch(hex)) return null;
    if (hex.length == 3) {
      hex = hex.split('').map((c) => '$c$c').join();
    }
    if (hex.length == 6) hex = 'FF$hex';
    if (hex.length != 8) return null;
    return Color(int.parse(hex, radix: 16));
  }
}
