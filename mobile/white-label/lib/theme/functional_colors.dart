import 'package:flutter/painting.dart';

/// The colours that mean a **state**, not a brand.
///
/// Success, danger, warning and info read the same in every merchant's app —
/// green is "paid", red is "failed" — so they are not part of the merchant
/// palette and are not derived from a brand colour (P3-2). They are the values
/// the app has always drawn; keeping them here is what lets a test assert that
/// everything else in a theme belongs to the merchant.
abstract final class FunctionalColors {
  /// Paid, delivered, in stock.
  static const Color success = Color(0xFF04BB7B);

  /// A light success surface (badges, chips).
  static const Color successContainer = Color(0xFF9AECC6);

  /// Failed, cancelled, out of stock, destructive actions.
  static const Color danger = Color(0xFFFF4040);

  /// A neutral container behind grouped rows.
  static const Color neutralContainer = Color(0xFFE9EEF4);

  /// Elevation shadow in the light theme.
  static const Color shadow = Color(0xFF66717C);

  /// Elevation shadow in the dark theme.
  static const Color shadowDark = Color(0xFFF4F7FC);

  /// The dark theme's neutral container.
  static const Color neutralContainerDark = Color(0xFF6C7A8E);

  /// A warm highlight used by the night surfaces for a transient accent.
  static const Color highlightDark = Color(0xFFFB6C4C);

  /// The dark theme's scrim over images and sheets.
  static const Color scrimDark = Color(0x912A2A2A);
}
