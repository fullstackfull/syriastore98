import 'dart:math' as math;

import 'package:flutter/foundation.dart';
import 'package:flutter/painting.dart';

import 'launch_colors.dart';
import 'merchant_runtime_config.dart';

/// One merchant's chrome palette, derived from the branding colours of its
/// manifest (P3-2).
///
/// The template ships without a merchant, so the reusable code may not carry a
/// brand palette of its own (D-023, OI-057). What it carries instead is this
/// derivation: a merchant gives a primary colour — and, if it wants, a
/// secondary one — and every other colour the chrome needs (text, surfaces,
/// hairlines, gradients, the label colour on a filled button) follows from it
/// by a pure function. Two merchants therefore get two different palettes from
/// the same code, and a build without a merchant gets [template], the
/// template's own launch colour, never a former merchant's violet.
///
/// Readability is part of the derivation, not of the caller: the text colours
/// are stepped toward black or white until they keep the WCAG 2.1 ratio the
/// role needs against the surface they sit on (7:1 for body text, 4.5:1 for
/// secondary and hint text and for a label on a filled colour). A brand colour
/// that is nearly white or nearly black therefore still gives a usable app.
///
/// Server-published section tokens (`ThemeStyle`) keep winning inside App
/// Builder sections; this is the app-side chrome and the fallback for a token
/// the server did not send.
@immutable
class MerchantPalette {
  const MerchantPalette({
    required this.primary,
    required this.secondary,
    required this.accent,
    required this.onPrimary,
    required this.onSecondary,
    required this.onAccent,
    required this.ink,
    required this.inkSoft,
    required this.surface,
    required this.surfaceDeep,
    required this.mutedText,
    required this.hairline,
    required this.darkBackground,
    required this.darkSurface,
    required this.darkElevated,
    required this.onDark,
    required this.darkMuted,
    required this.gradientFar,
    this.star = functionalStar,
  });

  /// The rating colour. It says "stars", not "this merchant": every shop's
  /// review stars are the same warm amber, so it is a functional constant and
  /// not part of the derivation.
  static const Color functionalStar = Color(0xFFF5A623);

  static const Color _white = Color(0xFFFFFFFF);
  static const Color _black = Color(0xFF000000);

  /// Below this saturation a colour counts as grey: a grey brand stays grey
  /// instead of being given an invented hue.
  static const double _greyThreshold = 0.08;

  /// The palette of the template itself: the launch background it already
  /// ships (`#1A237E`), so the splash, the native launch screen and the chrome
  /// agree before any merchant data exists.
  static final MerchantPalette template =
      MerchantPalette.fromColors(primary: LaunchColors.templateBackground);

  /// The palette of the merchant [branding] of a runtime configuration
  /// document. A missing or unreadable colour falls back to the template's,
  /// never to another merchant's: `branding.invalidColorFields` already carries
  /// the complaint for the caller to log.
  factory MerchantPalette.fromBranding(BrandingTokens? branding) =>
      MerchantPalette.fromColors(
        primary: branding?.primaryColor ?? template.primary,
        secondary: branding?.secondaryColor,
      );

  /// Derives the whole palette from [primary] (and [secondary] when the
  /// merchant set one). Pure: the same arguments always give the same colours.
  factory MerchantPalette.fromColors({
    required Color primary,
    Color? secondary,
  }) {
    final base = HSLColor.fromColor(primary);
    final grey = base.saturation < _greyThreshold;
    final hue = base.hue;

    // A coloured brand gets a neighbouring hue for the secondary role and a
    // further one for the accent; a grey brand gets lighter and darker greys.
    final second = secondary ??
        (grey
            ? _hsl(hue, base.saturation, _shift(base.lightness, 0.18)).toColor()
            : _hsl(hue + 38, math.max(base.saturation, 0.45), 0.52).toColor());
    final accent = grey
        ? _hsl(hue, base.saturation, _shift(base.lightness, -0.18)).toColor()
        : _hsl(hue - 45, math.max(base.saturation, 0.50), 0.50).toColor();

    // Surfaces: the faintest tint of the brand hue, so cards and the scaffold
    // belong to the same family without competing with content.
    final tint = grey ? 0.0 : math.min(base.saturation * 0.25, 0.12);
    final surface = _hsl(hue, tint, 0.975).toColor();
    final surfaceDeep = _hsl(hue, tint, 0.945).toColor();

    // Text: start in the brand family, then step toward black until the role's
    // ratio holds against BOTH surfaces (the deeper one is the harder case).
    final textBackdrops = <Color>[surface, surfaceDeep];
    final inkSaturation = grey ? 0.0 : math.min(base.saturation * 0.6, 0.5);
    final ink = _solve(_hsl(hue, inkSaturation, 0.10), textBackdrops,
        ratio: 7.0, lighten: false);
    final inkSoft = _solve(_hsl(hue, inkSaturation, 0.24), textBackdrops,
        ratio: 4.5, lighten: false);
    final mutedText = _solve(
        _hsl(hue, grey ? 0.0 : tint * 2, 0.50), textBackdrops,
        ratio: 4.5, lighten: false);

    // The night surfaces: the same hue, kept dark, with text stepped toward
    // white until it is readable on both of them.
    final darkSaturation = grey ? 0.0 : math.min(base.saturation * 0.5, 0.45);
    final darkBackground = _hsl(hue, darkSaturation, 0.08).toColor();
    final darkSurface = _hsl(hue, darkSaturation, 0.13).toColor();
    final darkElevated = _hsl(hue, darkSaturation, 0.18).toColor();
    final darkBackdrops = <Color>[darkBackground, darkSurface, darkElevated];
    final onDark = _solve(_hsl(hue, grey ? 0.0 : 0.06, 0.95), darkBackdrops,
        ratio: 7.0, lighten: true);
    final darkMuted = _solve(_hsl(hue, grey ? 0.0 : 0.08, 0.70), darkBackdrops,
        ratio: 4.5, lighten: true);

    return MerchantPalette(
      primary: primary,
      secondary: second,
      accent: accent,
      onPrimary: _labelOn(<Color>[primary]),
      onSecondary: _labelOn(<Color>[second]),
      onAccent: _labelOn(<Color>[accent]),
      ink: ink,
      inkSoft: inkSoft,
      surface: surface,
      surfaceDeep: surfaceDeep,
      mutedText: mutedText,
      // The guideline hairline: the body colour at 9% opacity.
      hairline: ink.withAlpha(0x17),
      darkBackground: darkBackground,
      darkSurface: darkSurface,
      darkElevated: darkElevated,
      onDark: onDark,
      darkMuted: darkMuted,
      gradientFar: _readableBlend(primary, second, _labelOn(<Color>[primary])),
    );
  }

  /// The merchant's main brand colour, exactly as it was configured.
  final Color primary;

  /// The supporting brand colour (configured or derived from [primary]).
  final Color secondary;

  /// The third colour, for urgency and flash accents.
  final Color accent;

  /// Label colours (black or white, whichever reads better) for a surface
  /// filled with [primary], [secondary] or [accent].
  final Color onPrimary;
  final Color onSecondary;
  final Color onAccent;

  /// Body text (AAA on [surface]) and secondary text.
  final Color ink;
  final Color inkSoft;

  /// The page and card surfaces, and the deeper surface behind them.
  final Color surface;
  final Color surfaceDeep;

  /// Hint, helper and disabled text (AA on [surface]).
  final Color mutedText;

  /// Dividers and borders: [ink] at 9% opacity.
  final Color hairline;

  /// The dark theme's scaffold, cards and raised surfaces, in the merchant's
  /// own hue instead of a neutral grey.
  final Color darkBackground;
  final Color darkSurface;
  final Color darkElevated;

  /// Body text (AAA) and hint text (AA) on the dark surfaces.
  final Color onDark;
  final Color darkMuted;

  /// The far stop of [primaryGradient]: the primary blended toward the
  /// secondary as far as [onPrimary] stays readable over it. A header may
  /// therefore be a flat primary when the two brand colours are too far apart
  /// in lightness for one label colour to work over both.
  final Color gradientFar;

  /// Review stars; see [functionalStar].
  final Color star;

  /// Headers and primary buttons: [primary] to [secondary].
  LinearGradient get primaryGradient => LinearGradient(
        begin: const Alignment(-0.64, -0.77),
        end: const Alignment(0.64, 0.77),
        colors: <Color>[primary, gradientFar],
      );

  /// Flash deals and urgency strips: [secondary] to [accent].
  LinearGradient get flashGradient => LinearGradient(
        begin: AlignmentDirectional.centerStart,
        end: AlignmentDirectional.centerEnd,
        colors: <Color>[secondary, accent],
      );

  /// The dark campaign cover: three darkened steps of [primary].
  LinearGradient get campaignGradient => LinearGradient(
        begin: const Alignment(-0.42, -0.91),
        end: const Alignment(0.42, 0.91),
        colors: <Color>[
          _dark(primary, 0.34),
          _dark(primary, 0.22),
          _dark(primary, 0.12),
        ],
        stops: const <double>[0.0, 0.45, 0.85],
      );

  /// Every colour of the palette as `AARRGGBB`, for tests, logs and documents.
  /// Deterministic and ordered, so two palettes can be compared field by field.
  Map<String, String> describe() => <String, String>{
        'primary': _hex(primary),
        'secondary': _hex(secondary),
        'accent': _hex(accent),
        'onPrimary': _hex(onPrimary),
        'onSecondary': _hex(onSecondary),
        'onAccent': _hex(onAccent),
        'ink': _hex(ink),
        'inkSoft': _hex(inkSoft),
        'surface': _hex(surface),
        'surfaceDeep': _hex(surfaceDeep),
        'mutedText': _hex(mutedText),
        'hairline': _hex(hairline),
        'darkBackground': _hex(darkBackground),
        'darkSurface': _hex(darkSurface),
        'darkElevated': _hex(darkElevated),
        'onDark': _hex(onDark),
        'darkMuted': _hex(darkMuted),
        'gradientFar': _hex(gradientFar),
        'star': _hex(star),
      };

  /// The WCAG 2.1 contrast ratio between two opaque colours (1 to 21).
  static double contrastRatio(Color a, Color b) {
    final la = a.computeLuminance();
    final lb = b.computeLuminance();
    return (math.max(la, lb) + 0.05) / (math.min(la, lb) + 0.05);
  }

  /// Black or white, whichever keeps the better worst-case contrast over every
  /// colour the label can sit on.
  static Color _labelOn(List<Color> backdrops) {
    double worst(Color foreground) => backdrops
        .map((b) => contrastRatio(foreground, b))
        .reduce((a, b) => math.min(a, b));
    return worst(_white) >= worst(_black) ? _white : _black;
  }

  static HSLColor _hsl(double hue, double saturation, double lightness) =>
      HSLColor.fromAHSL(1, ((hue % 360) + 360) % 360,
          saturation.clamp(0.0, 1.0), lightness.clamp(0.0, 1.0));

  /// [start] stepped toward black (or white) until it keeps [ratio] against
  /// every backdrop. Black and white always do, so this terminates.
  static Color _solve(HSLColor start, List<Color> backdrops,
      {required double ratio, required bool lighten}) {
    var current = start;
    for (var i = 0; i < 60; i++) {
      final colour = current.toColor();
      final worst = backdrops
          .map((b) => contrastRatio(colour, b))
          .reduce((a, b) => math.min(a, b));
      if (worst >= ratio) return colour;
      final next =
          (current.lightness + (lighten ? 0.02 : -0.02)).clamp(0.0, 1.0);
      if (next == current.lightness) break;
      current = current.withLightness(next);
    }
    return current.toColor();
  }

  /// [from] blended toward [to] as far as [label] stays readable (3:1, the
  /// WCAG ratio for large text and graphics) over the result. The steps are
  /// fixed, so the answer is deterministic.
  static Color _readableBlend(Color from, Color to, Color label) {
    for (final t in const <double>[0.65, 0.5, 0.35, 0.2]) {
      final blended = Color.lerp(from, to, t)!;
      if (contrastRatio(label, blended) >= 3.0) return blended;
    }
    return from;
  }

  /// Keeps a grey palette inside the greys: the lightness moves by [delta],
  /// away from the edge when there is no room in that direction.
  static double _shift(double lightness, double delta) {
    final moved = lightness + delta;
    if (moved >= 0.08 && moved <= 0.92) return moved;
    return (lightness - delta).clamp(0.08, 0.92);
  }

  static Color _dark(Color colour, double amount) {
    final hsl = HSLColor.fromColor(colour);
    return hsl
        .withLightness((hsl.lightness * (1 - amount)).clamp(0.0, 0.45))
        .withSaturation(math.max(hsl.saturation, 0.25))
        .toColor();
  }

  static String _hex(Color colour) =>
      // ignore: deprecated_member_use
      colour.value.toRadixString(16).padLeft(8, '0').toUpperCase();

  @override
  bool operator ==(Object other) =>
      other is MerchantPalette &&
      other.primary == primary &&
      other.secondary == secondary &&
      other.accent == accent &&
      other.onPrimary == onPrimary &&
      other.onSecondary == onSecondary &&
      other.onAccent == onAccent &&
      other.ink == ink &&
      other.inkSoft == inkSoft &&
      other.surface == surface &&
      other.surfaceDeep == surfaceDeep &&
      other.mutedText == mutedText &&
      other.hairline == hairline &&
      other.darkBackground == darkBackground &&
      other.darkSurface == darkSurface &&
      other.darkElevated == darkElevated &&
      other.onDark == onDark &&
      other.darkMuted == darkMuted &&
      other.gradientFar == gradientFar &&
      other.star == star;

  @override
  int get hashCode => Object.hashAll(<Object>[
        primary,
        secondary,
        accent,
        onPrimary,
        onSecondary,
        onAccent,
        ink,
        inkSoft,
        surface,
        surfaceDeep,
        mutedText,
        hairline,
        darkBackground,
        darkSurface,
        darkElevated,
        onDark,
        darkMuted,
        gradientFar,
        star,
      ]);

  @override
  String toString() => 'MerchantPalette(${_hex(primary)}/${_hex(secondary)})';
}
