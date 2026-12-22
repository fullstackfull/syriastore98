import 'package:syriapharmacy/core/config/app_build_config.dart';

/// Where "Become a merchant" sends a shopper (registration page, vendor app).
///
/// Merchant-specific, so it comes from the build (`VENDOR_PORTAL_URL`,
/// `VENDOR_APP_ANDROID_PACKAGE`, `VENDOR_APP_SCHEME`) and from the shop
/// configuration's vendor-app store links, never from literals (D-023). When
/// none is configured the entry is hidden; the screen itself stays in the code
/// base (feature preservation).
class VendorPortal {
  const VendorPortal({
    this.registrationUrl = '',
    this.androidPackage = '',
    this.appScheme = '',
  });

  static const VendorPortal empty = VendorPortal();

  factory VendorPortal.fromBuild() => const VendorPortal(
        registrationUrl: BuildDefines.vendorPortalUrl,
        androidPackage: BuildDefines.vendorAppAndroidPackage,
        appScheme: BuildDefines.vendorAppScheme,
      );

  final String registrationUrl;
  final String androidPackage;
  final String appScheme;

  /// `scheme://` for launching the vendor app, or '' when none is configured.
  String get launchScheme {
    final s = appScheme.trim().replaceAll('://', '');
    return s.isEmpty ? '' : '$s://';
  }

  /// There is somewhere to send the shopper.
  bool isAvailable({String? androidStoreLink, String? iosStoreLink}) =>
      registrationUrl.trim().isNotEmpty ||
      (androidStoreLink ?? '').trim().isNotEmpty ||
      (iosStoreLink ?? '').trim().isNotEmpty;
}
