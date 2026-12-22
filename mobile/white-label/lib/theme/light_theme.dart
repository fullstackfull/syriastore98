import 'package:flutter/material.dart';
import 'package:syriapharmacy/core/animations/app_animations.dart';
import 'package:syriapharmacy/core/config/merchant_palette.dart';
import 'package:syriapharmacy/theme/custom_theme_colors.dart';
import 'package:syriapharmacy/theme/functional_colors.dart';
import 'package:syriapharmacy/core/config/merchant_typography.dart';

/// The light theme of **this merchant**.
///
/// Every brand colour comes from the palette in force ([BrandColors], which the
/// startup installs from the merchant's runtime configuration, P3-2). The
/// colours that mean a state rather than a brand — success, danger, warning,
/// info, shadows — are in [FunctionalColors] and are the same for every
/// merchant.
///
/// [primaryColor] and [secondaryColor] override the palette for this theme
/// only: the legacy shop configuration publishes a colour pair at runtime
/// (`SplashController.initConfig` -> `ThemeController.setThemeColor`), and a
/// shop that sends one must see it. Before P3-2 both arguments were accepted
/// and then ignored, so a server-published colour never reached the UI.
ThemeData light({Color? primaryColor, Color? secondaryColor}) {
  final palette = themePalette(primaryColor, secondaryColor);
  return ThemeData(
    fontFamily: MerchantTypography.family,
    primaryColor: palette.primary,
    brightness: Brightness.light,
    highlightColor: Colors.white,
    hintColor: palette.mutedText, // Border Color
    splashColor: Colors.transparent,
    cardColor: Colors.white,
    scaffoldBackgroundColor: Colors.white,
    textTheme: TextTheme(
      bodyLarge: TextStyle(color: palette.ink), // Text color primary
      bodyMedium: TextStyle(color: palette.primary), // Text color Secondary
      bodySmall: TextStyle(color: palette.mutedText), // Text color Light grey
      titleMedium: TextStyle(color: palette.inkSoft),
    ),
    colorScheme: ColorScheme.light(
      primary: palette.primary, // Primary Color
      secondary: palette.secondary, // Secondary Color
      tertiary: palette.surfaceDeep, // Warning Color
      tertiaryContainer: palette.surfaceDeep,
      onTertiaryContainer: FunctionalColors.success, // Success Color
      onPrimary: palette.onPrimary,
      surface: palette.surface,
      onSecondary: palette.accent,
      error: FunctionalColors.danger, // Danger Color
      onSecondaryContainer: palette.surface,
      outline: palette.secondary, // Info Color
      onTertiary: palette.surfaceDeep,
      shadow: FunctionalColors.shadow,
      primaryContainer: FunctionalColors.successContainer,
      secondaryContainer: FunctionalColors.neutralContainer,
    ),
    pageTransitionsTheme: const PageTransitionsTheme(builders: {
      TargetPlatform.android: PremiumPageTransitionsBuilder(),
      TargetPlatform.iOS: PremiumPageTransitionsBuilder(),
      TargetPlatform.fuchsia: PremiumPageTransitionsBuilder(),
      TargetPlatform.macOS: PremiumPageTransitionsBuilder(),
      TargetPlatform.windows: PremiumPageTransitionsBuilder(),
      TargetPlatform.linux: PremiumPageTransitionsBuilder(),
    }),
  );
}

/// The palette a theme is built from: the merchant's, with the colours a
/// runtime configuration published applied on top when it sent any. Deriving
/// from the pair keeps the supporting colours (text, surfaces, gradients)
/// consistent with the colours the shop actually sent.
MerchantPalette themePalette(Color? primaryColor, Color? secondaryColor) {
  if (primaryColor == null && secondaryColor == null) {
    return BrandColors.palette;
  }
  return MerchantPalette.fromColors(
    primary: primaryColor ?? BrandColors.palette.primary,
    secondary: secondaryColor,
  );
}
