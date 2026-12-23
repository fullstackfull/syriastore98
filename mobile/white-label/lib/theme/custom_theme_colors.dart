import 'package:flutter/material.dart';
import 'package:syriapharmacy/core/config/merchant_palette.dart';

/// The chrome palette the app draws with.
///
/// Single source for the guideline colours so a widget never re-types a hex.
/// The values are **the merchant's**: [apply] installs the palette derived
/// from the merchant's branding once the runtime configuration has been
/// resolved at startup (P3-2), and until then — and in a build that has no
/// merchant — the template's own palette is used. No brand colour is compiled
/// into this file any more (D-023, OI-057).
///
/// Server-published theme tokens (`ThemeStyle`) still win inside App Builder
/// sections; these are the app-side fallback and the chrome palette.
///
/// It is static because the app is one merchant's app: a build serves exactly
/// one palette, installed before the first frame. A test that installs one
/// must restore the template palette afterwards ([resetToTemplate]).
abstract final class BrandColors {
  static MerchantPalette _palette = MerchantPalette.template;

  /// The palette in force.
  static MerchantPalette get palette => _palette;

  /// Installs [palette] (called once at startup, from the resolved merchant
  /// configuration).
  static void apply(MerchantPalette palette) => _palette = palette;

  /// Restores the template's palette: the state of a build without a merchant.
  static void resetToTemplate() => _palette = MerchantPalette.template;

  /// The merchant's main brand colour. Headers, primary buttons, active icons.
  static Color get primary => _palette.primary;

  /// The supporting brand colour (the former `blue` role).
  static Color get blue => _palette.secondary;

  /// The accent for urgency and flash deals (the former `magenta` role).
  static Color get magenta => _palette.accent;

  /// Body text, AAA on [surface].
  static Color get ink => _palette.ink;

  /// Secondary text and titles.
  static Color get inkSoft => _palette.inkSoft;

  /// The page and card surface, and the deeper surface behind it.
  static Color get surface => _palette.surface;
  static Color get surfaceDeep => _palette.surfaceDeep;

  /// Hint, helper and disabled text, AA on [surface].
  static Color get mutedText => _palette.mutedText;

  /// Review stars (a functional colour, the same in every shop).
  static Color get star => _palette.star;

  /// Dividers and borders: the body colour at 9% opacity.
  static Color get hairline => _palette.hairline;

  /// A readable label on a surface filled with [primary] / [blue] / [magenta].
  static Color get onPrimary => _palette.onPrimary;
  static Color get onSecondary => _palette.onSecondary;
  static Color get onAccent => _palette.onAccent;
}

/// The three approved gradients, built from the palette in force.
abstract final class BrandGradients {
  /// Primary 140°: brand → supporting colour. Headers, primary buttons, «أضف».
  static LinearGradient get primary => BrandColors.palette.primaryGradient;

  /// Flash strip: supporting colour → accent. Flash deals and urgency accents.
  static LinearGradient get flash => BrandColors.palette.flashGradient;

  /// Dark cover 155°: the brand colour darkened, for campaign backgrounds.
  static LinearGradient get campaign => BrandColors.palette.campaignGradient;
}
