import 'bundled_fonts.dart';
import 'merchant_runtime_config.dart';

/// Which of the bundled type families this merchant's app is set in (BR-11).
///
/// A font is an **asset**: the app can only draw a family that is compiled
/// into it (`pubspec.yaml`), so a runtime token can *select* among the
/// bundled families and nothing more. Shipping a merchant's own font file is
/// build-time work for the generator (a new asset plus a `pubspec.yaml`
/// entry), which is why the manifest carries a selection and not a file.
///
/// Installed once at startup, like the palette, because a build serves one
/// merchant. A test that installs one must restore the template's
/// ([resetToTemplate]).
abstract final class MerchantTypography {
  /// The families `pubspec.yaml` declares. A value outside this set cannot be
  /// drawn, so it is refused rather than silently falling back inside Flutter
  /// (which would show the platform font and look like a bug).
  static const Set<String> bundledFamilies = <String>{
    'IBM_Plex_Sans_Arabic',
    'Tajawal',
  };

  /// What the template is set in, and the fallback for everything else.
  static const String templateFamily = 'IBM_Plex_Sans_Arabic';

  static String _family = templateFamily;

  /// The family in force.
  static String get family => _family;

  /// Installs [family] when it is one of [bundledFamilies]; any other value
  /// leaves the template's family in place.
  static void apply(String? family) {
    _family = isBundled(family) ? family! : templateFamily;
  }

  /// Back to the template's family.
  static void resetToTemplate() => _family = templateFamily;

  static bool isBundled(String? family) => BundledFonts.isBundled(family);

  /// The family a merchant's branding asks for, or the template's.
  static String familyFrom(BrandingTokens? branding) =>
      isBundled(branding?.fontFamily) ? branding!.fontFamily! : templateFamily;
}
