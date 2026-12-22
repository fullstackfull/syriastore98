import 'package:flutter/foundation.dart';
import 'package:syriapharmacy/localization/models/language_model.dart';
import 'package:syriapharmacy/utill/images.dart';

import 'app_build_config.dart';
import 'feature_capabilities.dart';
import 'merchant_runtime_config.dart';

/// What the shopper sees of **this merchant**: its name, the languages it
/// sells in, its currency, how to reach it, where its shop lives on social
/// media, and which features it bought (P3-1).
///
/// One accessor over the resolved runtime document, so no screen has to know
/// where a value comes from or what to do when it is missing. The rule is the
/// same everywhere: the merchant's own value when the document carries a
/// usable one, the build-time template value otherwise. A development build
/// without a merchant document therefore behaves exactly as before, and a
/// merchant's export never shows another merchant's value, because nothing but
/// its own document and the template defaults is read.
///
/// What is NOT here: anything the server owns at runtime (the shop
/// configuration of the legacy backend, catalogue, prices) and anything
/// secret. See docs/architecture/BUILD-TIME-VS-RUNTIME.md.
@immutable
class MerchantPresentation {
  const MerchantPresentation({required this.config, required this.build});

  final MerchantRuntimeConfig config;
  final AppBuildConfig build;

  /// The language catalogues the app ships (`assets/language/*.json`). A
  /// merchant can choose among these; a language the app cannot translate into
  /// is dropped rather than shown half-translated.
  static const Map<String, String> languageAssets = <String, String>{
    'ar': Images.ar,
    'en': Images.en,
    'bn': Images.bn,
    'es': Images.es,
    'hi': Images.hi,
  };

  /// The template's own catalogue, used when a merchant named none.
  static List<LanguageModel> get templateLanguages => <LanguageModel>[
        LanguageModel(
            imageUrl: Images.ar,
            languageName: 'Arabic',
            countryCode: 'SA',
            languageCode: 'ar'),
        LanguageModel(
            imageUrl: Images.en,
            languageName: 'English',
            countryCode: 'US',
            languageCode: 'en'),
      ];

  /// The merchant's name in the app's current language, or its display name.
  String get name => nameFor('');

  /// The merchant's name in [languageCode]; the display name when that
  /// language has no translation, the build-time app name when the document
  /// carries no name at all.
  String nameFor(String languageCode) {
    final localized = config.localizedNames[languageCode]?.trim();
    if (localized != null && localized.isNotEmpty) return localized;
    final display = config.displayName.trim();
    return display.isEmpty ? build.appName : display;
  }

  /// The languages this merchant sells in, in the order it listed them, each
  /// with the flag the picker draws. The template catalogue when it named none.
  List<LanguageModel> get languages {
    final chosen = <LanguageModel>[];
    for (final option in config.languages) {
      final flag = languageAssets[option.code];
      if (flag == null) continue; // no catalogue: do not offer it
      chosen.add(LanguageModel(
        imageUrl: flag,
        languageName: option.name,
        countryCode: option.countryCode.isEmpty
            ? option.code.toUpperCase()
            : option.countryCode,
        languageCode: option.code,
      ));
    }
    return chosen.isEmpty ? templateLanguages : chosen;
  }

  /// The language the app starts in: the merchant's default when it is one of
  /// [languages], else the first of them.
  String get defaultLanguageCode {
    final offered = languages;
    final preferred = config.defaultLanguage;
    if (offered.any((l) => l.languageCode == preferred)) return preferred;
    return offered.first.languageCode!;
  }

  /// The merchant's default currency, or null when its document names none (in
  /// which case the caller keeps the shop configuration it already uses).
  CurrencyOption? get currency {
    final code = config.defaultCurrency;
    if (code == null) return null;
    for (final option in config.currencies) {
      if (option.code == code) return option;
    }
    return null;
  }

  /// [amount] in the merchant's currency, grouped in thousands, with the
  /// symbol where the merchant wants it. Null when no currency is configured.
  String? format(num amount) {
    final money = currency;
    return money == null ? null : formatIn(money, amount);
  }

  /// [amount] in [money], in the one spelling every price of this app uses.
  static String formatIn(CurrencyOption money, num amount) {
    final fixed = amount.toDouble().toStringAsFixed(money.decimals);
    final dot = fixed.indexOf('.');
    final whole = dot < 0 ? fixed : fixed.substring(0, dot);
    final fraction = dot < 0 ? '' : fixed.substring(dot);
    final grouped = whole.replaceAllMapped(
        RegExp(r'(\d{1,3})(?=(\d{3})+(?!\d))'), (m) => '${m[1]},');
    final number = '$grouped$fraction';
    return money.symbolAfter
        ? '$number ${money.symbol}'
        : '${money.symbol}$number';
  }

  /// The ways to reach this merchant that it actually filled in, in a stable
  /// order (e-mail, phone, WhatsApp, address).
  List<MerchantContact> get contacts {
    final contact = config.contact;
    final found = <MerchantContact>[];
    void add(MerchantContactKind kind, String? value) {
      final text = value?.trim();
      if (text == null || text.isEmpty) return;
      found.add(MerchantContact(kind: kind, value: text));
    }

    add(MerchantContactKind.email, contact.email);
    add(MerchantContactKind.phone, contact.phone);
    add(MerchantContactKind.whatsapp, contact.whatsapp);
    add(MerchantContactKind.address, contact.address);
    return List.unmodifiable(found);
  }

  /// The one rule for every URL a merchant publishes in its document: the
  /// absolute `https` URL [raw] names, or null when it is unusable.
  ///
  /// A relative path has no host to resolve against, `http` is refused by the
  /// transport policy anyway (cleartext is off, D-023) and any other scheme
  /// would open something the shopper did not ask for. Both consumers
  /// ([socialLinks] and [logoFor]) share this so the two cannot drift apart.
  static Uri? publishedUrl(String? raw) {
    final text = raw?.trim();
    if (text == null || text.isEmpty) return null;
    final uri = Uri.tryParse(text);
    if (uri == null ||
        uri.scheme.toLowerCase() != 'https' ||
        uri.host.isEmpty) {
      return null;
    }
    return uri;
  }

  /// The merchant's social accounts, ordered by network name so the row of
  /// icons never reshuffles. A link that is not an absolute `https` URL is
  /// dropped: it would either fail to open or open something unexpected.
  List<MerchantSocialLink> get socialLinks {
    final links = <MerchantSocialLink>[];
    final networks = config.socialLinks.keys.toList()..sort();
    for (final network in networks) {
      final uri = publishedUrl(config.socialLinks[network]);
      if (uri == null) continue;
      links.add(MerchantSocialLink(network: network, url: uri));
    }
    return List.unmodifiable(links);
  }

  /// The merchant's logo to draw on a [brightness] surface, or null when it
  /// published none this app can fetch — the caller then draws the bundled
  /// lockup (`MerchantLogo`, BR-9).
  ///
  /// Precedence: on a dark surface the merchant's own dark logo when it has
  /// one, otherwise its light logo. A merchant that published a single logo
  /// therefore keeps it at night instead of losing its logo, and the
  /// validation rule above is applied once, here, not again in the widget.
  Uri? logoFor(Brightness brightness) {
    if (brightness == Brightness.dark) {
      final dark = publishedUrl(config.branding.darkLogoUrl);
      if (dark != null) return dark;
    }
    return publishedUrl(config.branding.logoUrl);
  }

  /// Whether [feature] is available in this merchant's app. Everything is
  /// enabled unless the merchant's document switched it off, so a missing
  /// document never hides a feature (feature-preservation rule).
  bool isEnabled(AppFeature feature) => config.features.isEnabled(feature);
}

/// A way to reach the merchant.
enum MerchantContactKind { email, phone, whatsapp, address }

@immutable
class MerchantContact {
  const MerchantContact({required this.kind, required this.value});

  final MerchantContactKind kind;
  final String value;

  /// What to open when the shopper taps it; an address has no scheme of its
  /// own, so it opens a map query.
  Uri get uri => switch (kind) {
        MerchantContactKind.email => Uri(scheme: 'mailto', path: value),
        MerchantContactKind.phone => Uri(scheme: 'tel', path: value),
        MerchantContactKind.whatsapp =>
          Uri.https('wa.me', '/${value.replaceAll(RegExp(r'[^0-9]'), '')}'),
        MerchantContactKind.address => Uri.https(
            'www.google.com', '/maps/search/', {'api': '1', 'query': value}),
      };

  @override
  bool operator ==(Object other) =>
      other is MerchantContact && other.kind == kind && other.value == value;

  @override
  int get hashCode => Object.hash(kind, value);
}

@immutable
class MerchantSocialLink {
  const MerchantSocialLink({required this.network, required this.url});

  /// `facebook`, `instagram`, `x`, `youtube`, `tiktok`, … as the merchant
  /// named it; the UI maps what it knows to an icon and shows the rest as text.
  final String network;
  final Uri url;

  @override
  bool operator ==(Object other) =>
      other is MerchantSocialLink &&
      other.network == network &&
      other.url == url;

  @override
  int get hashCode => Object.hash(network, url);
}
