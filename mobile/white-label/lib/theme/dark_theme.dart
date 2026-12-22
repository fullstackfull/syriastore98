import 'package:flutter/material.dart';
import 'package:syriapharmacy/core/animations/app_animations.dart';
import 'package:syriapharmacy/theme/functional_colors.dart';
import 'package:syriapharmacy/theme/light_theme.dart' show themePalette;
import 'package:syriapharmacy/core/config/merchant_typography.dart';

/// The dark theme of **this merchant**.
///
/// The night surfaces keep the merchant's own hue instead of a neutral grey,
/// and the text on them is stepped until it is readable (the palette solves
/// that, not this file). State colours come from [FunctionalColors].
///
/// Like [light], the two arguments override the palette for this theme only,
/// so a colour pair published by the shop configuration reaches the UI (P3-2).
ThemeData dark({Color? primaryColor, Color? secondaryColor}) {
  final palette = themePalette(primaryColor, secondaryColor);
  return ThemeData(
    fontFamily: MerchantTypography.family,
    primaryColor: palette.primary,
    brightness: Brightness.dark,
    highlightColor: palette.darkElevated,
    hintColor: palette.darkMuted,
    cardColor: palette.darkSurface,
    scaffoldBackgroundColor: palette.darkBackground,
    splashColor: Colors.transparent,
    textTheme: TextTheme(
      bodyLarge: TextStyle(color: palette.onDark), // Text color primary
      bodyMedium: TextStyle(color: palette.onDark), // Text color Secondary
      bodySmall: TextStyle(color: palette.onDark), // Text color Light grey
    ),
    colorScheme: ColorScheme.dark(
      primary: palette.primary, // Primary Color
      secondary: palette.secondary, // Secondary Color
      tertiary: palette.darkElevated, // Warning Color
      tertiaryContainer: FunctionalColors.neutralContainerDark,
      surface: palette.darkSurface,
      onPrimary: palette.onPrimary,
      onTertiaryContainer: FunctionalColors.success, // Success Color
      primaryContainer: FunctionalColors.successContainer,
      onSecondaryContainer: FunctionalColors.scrimDark,
      outline: palette.secondary, // Info Color
      onTertiary: palette.darkMuted,
      secondaryContainer: FunctionalColors.neutralContainer,
      onSecondary: palette.accent,
      surfaceContainer: FunctionalColors.highlightDark,
      error: FunctionalColors.danger, // Danger Color
      shadow: FunctionalColors.shadowDark,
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
