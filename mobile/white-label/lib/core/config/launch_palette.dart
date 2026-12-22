import 'dart:math' as math;

import 'package:flutter/foundation.dart' show immutable, listEquals;
import 'package:flutter/painting.dart';

/// Every colour of the launch overlay, derived from the launch background
/// (`LAUNCH_BACKGROUND`) by one pure function.
///
/// The overlay used to carry a fixed header gradient, rule, glow and hairline
/// from a previous brand, and a hard-coded white wordmark: on a merchant colour
/// other than the dark template it crossfaded into someone else's palette, and
/// on a light colour it drew white on white. Nothing here is a literal brand
/// colour (D-023): the cover is a lighter tint of the background, the header
/// and the rule are hue-shifted relatives of it, and the foreground (wordmark,
/// mark, sparkle) is white or black, whichever reads better.
///
/// Pure and deterministic: the same colour always gives the same palette, so
/// a test can pin it and a merchant sees the same opening every launch.
@immutable
class LaunchPalette {
  const LaunchPalette({
    required this.background,
    required this.cover,
    required this.header,
    required this.strip,
    required this.glow,
    required this.foreground,
    required this.accent,
    required this.hairlineTrack,
  });

  /// The smallest contrast ratio (WCAG) the foreground keeps against every
  /// layer it is drawn over, and the accents keep against the background. 3:1
  /// is the threshold for large text; the wordmark is large and bold.
  static const double minimumContrast = 3.0;

  static const Color _white = Color(0xFFFFFFFF);
  static const Color _ink = Color(0xFF000000);

  /// The palette for [background] (its alpha is ignored: the surface is opaque).
  factory LaunchPalette.fromBackground(Color background) {
    final base = background.withValues(alpha: 1);
    final cover = coverFor(base);

    // The wordmark and the mark are drawn over the flat layer and then over the
    // cover gradient; pick whichever of white / black keeps the better worst
    // case over all of them (ties go to white, the template's own look).
    final backdrops = <Color>[base, ...cover];
    final foreground =
        _worstContrast(_white, backdrops) >= _worstContrast(_ink, backdrops)
            ? _white
            : _ink;
    final onDark = foreground == _white;

    final hsl = HSLColor.fromColor(base);
    // A grey stays grey: nothing is invented for an achromatic background.
    final saturation = math.min(hsl.saturation, 0.85);

    // Header: the gradient the cover settles into and the small mark rides on,
    // so the foreground must stay readable on it. Same family as the
    // background, one step toward the side opposite the foreground.
    final headerLightness = onDark
        ? (hsl.lightness + 0.12).clamp(0.18, 0.5)
        : (hsl.lightness - 0.12).clamp(0.5, 0.85);
    final header = <Color>[
      _solve(_hsl(hsl.hue - 32, saturation, headerLightness), foreground,
          lighten: !onDark),
      _solve(_hsl(hsl.hue + 32, saturation, headerLightness), foreground,
          lighten: !onDark),
    ];

    // Rule, glow and hairline sit on the background: they must stand out from
    // it, so they move toward the foreground's side.
    final accentLightness = onDark ? 0.6 : 0.35;
    final strip = <Color>[
      _solve(_hsl(hsl.hue + 40, saturation, accentLightness), base,
          lighten: onDark),
      _solve(_hsl(hsl.hue + 100, saturation, accentLightness), base,
          lighten: onDark),
    ];
    final accent = strip.first;

    return LaunchPalette(
      background: base,
      cover: cover,
      header: header,
      strip: strip,
      glow: <Color>[
        accent.withValues(alpha: 0.30),
        accent.withValues(alpha: 0),
      ],
      foreground: foreground,
      accent: accent,
      hairlineTrack: foreground.withValues(alpha: 0.12),
    );
  }

  /// The three stops of the opening cover gradient, light to dark, derived from
  /// [base] so the cover always belongs to the same colour family.
  static List<Color> coverFor(Color base) => <Color>[
        Color.lerp(base, _white, 0.20)!,
        Color.lerp(base, _white, 0.08)!,
        base,
      ];

  /// The WCAG contrast ratio between two colours (1 to 21; alpha is ignored).
  static double contrastRatio(Color a, Color b) {
    final la = a.computeLuminance();
    final lb = b.computeLuminance();
    return (math.max(la, lb) + 0.05) / (math.min(la, lb) + 0.05);
  }

  static double _worstContrast(Color foreground, List<Color> backdrops) =>
      backdrops
          .map((b) => contrastRatio(foreground, b))
          .reduce((a, b) => math.min(a, b));

  static HSLColor _hsl(double hue, double saturation, double lightness) =>
      HSLColor.fromAHSL(1, ((hue % 360) + 360) % 360, saturation, lightness);

  /// [start] with its lightness stepped toward white ([lighten]) or black until
  /// it keeps [minimumContrast] against [against]. White and black always do
  /// against a colour the foreground was chosen for, so it terminates in range.
  static Color _solve(HSLColor start, Color against, {required bool lighten}) {
    var current = start;
    for (var i = 0; i < 60; i++) {
      final colour = current.toColor();
      if (contrastRatio(colour, against) >= minimumContrast) return colour;
      final next =
          (current.lightness + (lighten ? 0.02 : -0.02)).clamp(0.0, 1.0);
      if (next == current.lightness) break;
      current = current.withLightness(next);
    }
    return current.toColor();
  }

  /// The flat layer: the launch background itself, opaque.
  final Color background;

  /// The opening cover gradient, light to dark (the last stop is [background]).
  final List<Color> cover;

  /// The two stops of the header gradient the cover crossfades into.
  final List<Color> header;

  /// The two stops of the short rule under the wordmark.
  final List<Color> strip;

  /// The glow behind the mark: the accent at 30 % fading to nothing.
  final List<Color> glow;

  /// The wordmark, the mark and the sparkle: white or black.
  final Color foreground;

  /// The hairline's moving part (and the glow's tint).
  final Color accent;

  /// The hairline's track: the foreground, faint.
  final Color hairlineTrack;

  @override
  bool operator ==(Object other) =>
      other is LaunchPalette &&
      other.background == background &&
      listEquals(other.cover, cover) &&
      listEquals(other.header, header) &&
      listEquals(other.strip, strip) &&
      listEquals(other.glow, glow) &&
      other.foreground == foreground &&
      other.accent == accent &&
      other.hairlineTrack == hairlineTrack;

  @override
  int get hashCode => Object.hash(
        background,
        Object.hashAll(cover),
        Object.hashAll(header),
        Object.hashAll(strip),
        Object.hashAll(glow),
        foreground,
        accent,
        hairlineTrack,
      );

  @override
  String toString() => 'LaunchPalette(background: $background, '
      'foreground: $foreground, accent: $accent)';
}
