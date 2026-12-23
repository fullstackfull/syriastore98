import 'package:flutter/painting.dart';

import 'app_build_config.dart';
import 'launch_palette.dart';

/// The launch surface's colours, from the build (`LAUNCH_BACKGROUND`).
///
/// The native launch screen (`colors.xml` launch_background) and the Flutter
/// sequence that takes over from it must be the same colour, or the handover
/// flashes. Both Flutter surfaces (the splash route and the launch overlay) read
/// it here instead of repeating a literal, so a merchant's colour changes in one
/// place and no merchant's colour lives in the reusable code (D-023).
abstract final class LaunchColors {
  /// The template's own colour (`#1A237E`), used when the define is missing or
  /// malformed.
  static const Color templateBackground = Color(0xFF1A237E);

  /// The build's launch background.
  static final Color background =
      parseLaunchBackground(BuildDefines.launchBackground);

  /// The three stops of the opening cover gradient, light to dark, derived from
  /// [base] so the cover always belongs to the same colour family.
  static List<Color> coverFor(Color base) => LaunchPalette.coverFor(base);

  /// Every colour of the launch overlay (cover, header, rule, glow, foreground,
  /// hairline), derived from the build's [background]; see [LaunchPalette].
  static final LaunchPalette palette = LaunchPalette.fromBackground(background);

  /// [coverFor] the build's [background].
  static final List<Color> cover = palette.cover;
}

/// Parses `#RRGGBB` (the `#` optional, any case) into an opaque colour; any
/// other value, including null and empty, is the template's colour. Never
/// throws.
Color parseLaunchBackground(String? raw) {
  final argb = parseHexRgb(raw);
  return argb == null ? LaunchColors.templateBackground : Color(argb);
}
