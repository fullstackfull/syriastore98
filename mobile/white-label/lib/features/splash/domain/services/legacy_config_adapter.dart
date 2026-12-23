import 'dart:ui' show Color;

import 'package:syriapharmacy/core/config/white_label.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';

/// Reads the legacy shop configuration (`GET /api/v1/config`, [ConfigModel])
/// as a [MerchantRuntimeConfig] (CFG-3).
///
/// A read-through view, not a migration: nothing in the app consumes the
/// result yet, [ConfigModel] stays the source of truth for the legacy screens,
/// and a configuration the merchant published (remote, cached or bundled)
/// always wins. Precedence, highest first:
/// published merchant configuration > legacy shop configuration > build
/// fallback.
///
/// * Over the **build fallback** (nothing published) the legacy shop supplies
///   the store name, contact details, currencies, brand colours, the minimum
///   app version and its capability decisions ([CapabilitySource.legacyShopConfig]).
/// * Over a **published** configuration the legacy shop only fills gaps
///   (contact fields, currencies, colours, minimum version that are missing);
///   it never replaces a published value and never touches capabilities.
///
/// Legacy quirks are not copied: the string `"null"` that
/// `company_phone.toString()` produces is no phone number; a currency without a
/// code, or an inactive one, is skipped; a default currency that is not among
/// the supported ones is dropped; a switched-off forced update sets no minimum.
/// An absent or unrecognised flag is *no decision*, never a silent "off".
///
/// Not mapped (no field in [MerchantRuntimeConfig] yet, tracked as CFG-4 in
/// docs/discovery/evidence/architecture/config_bootstrap_contract.md section
/// 8.2): maintenance state, per-platform update links, currency rates, media
/// and payment hosts, authentication policy, payment-method list, commerce
/// rules, content blocks and limits.
///
/// Returns [base] itself when there is nothing to add.
MerchantRuntimeConfig mergeLegacyShopConfig(
  MerchantRuntimeConfig base,
  ConfigModel? legacy, {
  required bool isIos,
}) {
  if (legacy == null) return base;

  final fromFallback = base.source == MerchantConfigOrigin.buildFallback;
  var merged = base;

  // ---- store name (only when nothing is published)
  if (fromFallback) {
    final name = _text(legacy.companyName);
    if (name != null && name != base.displayName) {
      merged = merged.copyWith(displayName: name);
    }
  }

  // ---- contact (fills gaps)
  final phone = _text(legacy.companyPhone);
  final email = _text(legacy.companyEmail);
  final contact = base.contact;
  if ((contact.phone == null && phone != null) ||
      (contact.email == null && email != null)) {
    merged = merged.copyWith(
      contact: ContactInfo(
        email: contact.email ?? email,
        phone: contact.phone ?? phone,
        whatsapp: contact.whatsapp,
        address: contact.address,
      ),
    );
  }

  // ---- currencies (fill when none are published)
  if (base.currencies.isEmpty) {
    final currencies = _currencies(legacy);
    if (currencies.isNotEmpty) {
      final defaultCode = _defaultCurrency(legacy, currencies);
      merged = merged.copyWith(
        currencies: currencies,
        defaultCurrency: base.defaultCurrency ?? defaultCode,
      );
    }
  }

  // ---- brand colours (fill gaps)
  final primary = _colour(legacy.primaryColorCode);
  final secondary = _colour(legacy.secondaryColorCode);
  final branding = base.branding;
  if ((branding.primaryColor == null && primary != null) ||
      (branding.secondaryColor == null && secondary != null)) {
    merged = merged.copyWith(
      branding: BrandingTokens(
        primaryColor: branding.primaryColor ?? primary,
        secondaryColor: branding.secondaryColor ?? secondary,
        logoUrl: branding.logoUrl,
        darkLogoUrl: branding.darkLogoUrl,
        themeMode: branding.themeMode,
        invalidColorFields: branding.invalidColorFields,
      ),
    );
  }

  // ---- forced update (per platform, honouring the shop's switch)
  final control = legacy.userAppVersionControl;
  final entry = isIos ? control?.forIos : control?.forAndroid;
  final disabled = <AppFeature>{};
  var decided = false;
  if (entry != null && entry.status != null) {
    decided = true;
    if (entry.status == 1) {
      final minimum = AppVersion.tryParse(entry.version);
      if (minimum != null && base.minAppVersion == null) {
        merged = merged.copyWith(
            minAppVersion: minimum, minAppVersionText: entry.version!.trim());
      }
    } else {
      disabled.add(AppFeature.forcedUpdate);
    }
  }

  // ---- capabilities (only over the build fallback)
  if (fromFallback) {
    void flag(bool? on, Iterable<AppFeature> features) {
      if (on == null) return;
      decided = true;
      if (!on) disabled.addAll(features);
    }

    bool? one(Object? v) =>
        v == 1 || v == '1' ? true : (v == 0 || v == '0' ? false : null);

    flag(one(legacy.walletStatus),
        const [AppFeature.wallet, AppFeature.walletPayment]);
    flag(one(legacy.loyaltyPointStatus), const [AppFeature.loyaltyPoints]);
    flag(one(legacy.refEarningStatus), const [AppFeature.referral]);
    flag(legacy.guestCheckOutDefaulted ? null : one(legacy.guestCheckOut),
        const [AppFeature.guestCheckout]);
    flag(one(legacy.mapApiStatus), const [AppFeature.maps]);
    flag(one(legacy.brandSetting), const [AppFeature.brands]);
    flag(one(legacy.digitalProductSetting), const [AppFeature.digitalProducts]);
    flag(legacy.cashOnDelivery, const [AppFeature.cashOnDelivery]);
    flag(legacy.digitalPayment, const [AppFeature.digitalPayment]);
    final mode = _text(legacy.businessMode);
    if (mode != null) flag(mode != 'single', const [AppFeature.multiVendor]);

    if (decided) {
      merged = merged.copyWith(
        features: FeatureCapabilities.fromMap(
          {for (final f in disabled) f.key: false},
          source: CapabilitySource.legacyShopConfig,
        ),
      );
    }
  }

  return merged;
}

/// A trimmed value, or null for blank text and for the string `"null"` the
/// legacy parser produces with `.toString()` on a missing key.
String? _text(String? value) {
  final v = value?.trim();
  if (v == null || v.isEmpty || v.toLowerCase() == 'null') return null;
  return v;
}

Color? _colour(String? value) {
  final v = _text(value);
  return v == null ? null : BrandingTokens.parseHexColor(v);
}

List<CurrencyOption> _currencies(ConfigModel legacy) {
  final decimals = (legacy.decimalPointSettingsDefaulted
          ? 2
          : legacy.decimalPointSettings ?? 2)
      .clamp(0, 6);
  final after = _text(legacy.currencySymbolPosition)?.toLowerCase() == 'right';
  final out = <CurrencyOption>[];
  for (final c in legacy.currencyList ?? const <CurrencyList>[]) {
    final code = _text(c.code)?.toUpperCase();
    if (code == null || c.status == false) continue;
    out.add(CurrencyOption(
      code: code,
      symbol: _text(c.symbol) ?? code,
      decimals: decimals,
      symbolAfter: after,
    ));
  }
  return List.unmodifiable(out);
}

/// The backend's default currency (it publishes the row id), as a code that
/// is among [supported]; null otherwise.
String? _defaultCurrency(ConfigModel legacy, List<CurrencyOption> supported) {
  final id = legacy.systemDefaultCurrency;
  if (id == null) return null;
  for (final c in legacy.currencyList ?? const <CurrencyList>[]) {
    if (c.id != id) continue;
    final code = _text(c.code)?.toUpperCase();
    return code != null && supported.any((s) => s.code == code) ? code : null;
  }
  return null;
}
