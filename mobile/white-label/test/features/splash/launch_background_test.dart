import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_svg/flutter_svg.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/launch_colors.dart';
import 'package:syriapharmacy/core/config/launch_palette.dart';
import 'package:syriapharmacy/features/splash/screens/splash_screen.dart';
import 'package:syriapharmacy/features/splash/widgets/launch_transition_widget.dart';

const _template = Color(0xFF1A237E);

/// Fictional merchant colours: a deep green and a near-white cream.
const _green = Color(0xFF0B3D2E);
const _cream = Color(0xFFF7F3EA);

Finder _coloredBox(Color color) =>
    find.byWidgetPredicate((w) => w is ColoredBox && w.color == color,
        description: 'ColoredBox $color');

Iterable<List<Color>> _linearGradients(WidgetTester tester) => tester
    .widgetList<DecoratedBox>(find.byType(DecoratedBox))
    .map((b) => b.decoration)
    .whereType<BoxDecoration>()
    .map((d) => d.gradient)
    .whereType<LinearGradient>()
    .map((g) => g.colors);

Iterable<RadialGradient> _radialGradients(WidgetTester tester) => tester
    .widgetList<DecoratedBox>(find.byType(DecoratedBox))
    .map((b) => b.decoration)
    .whereType<BoxDecoration>()
    .map((d) => d.gradient)
    .whereType<RadialGradient>();

/// The launch colour is the build's (LAUNCH_BACKGROUND), not a literal: with no
/// define both Flutter surfaces show the template's own colour. The surfaces
/// take an explicit colour as well (what a merchant build would compile in), so
/// a test can tell the configured value from a literal that happens to equal
/// the default.
void main() {
  testWidgets('the splash route holds the template colour by default',
      (tester) async {
    await tester.pumpWidget(const MaterialApp(home: SplashWidget()));

    expect(LaunchColors.background, _template);
    expect(_coloredBox(_template), findsOneWidget);
  });

  testWidgets('the launch overlay\'s base layer is the same colour',
      (tester) async {
    await tester.pumpWidget(MaterialApp(
      home: LaunchTransitionWidget(appReady: Completer<void>().future),
    ));
    await tester.pump(const Duration(milliseconds: 50));

    expect(_coloredBox(_template), findsWidgets);
    // Let the widget's 3 s hairline timer fire, then unmount.
    await tester.pump(const Duration(seconds: 4));
    await tester.pumpWidget(const SizedBox());
  });

  group('a configured launch colour reaches the Flutter surfaces', () {
    Future<void> pumpOverlay(WidgetTester tester, Color? background,
        {String wordmark = 'Zephyr Mart'}) async {
      await tester.pumpWidget(MaterialApp(
        home: LaunchTransitionWidget(
          appReady: Completer<void>().future,
          background: background,
          wordmark: wordmark,
        ),
      ));
      // The first pump starts the reveal's ticker; the second runs it past the
      // 650 ms reveal, where the wordmark, the rule and the sparkle are in.
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 700));
    }

    Future<void> unmount(WidgetTester tester) async {
      // Let the widget's 3 s hairline timer fire, then unmount.
      await tester.pump(const Duration(seconds: 4));
      await tester.pumpWidget(const SizedBox());
    }

    testWidgets('the splash route holds the configured colour', (tester) async {
      await tester.pumpWidget(
          const MaterialApp(home: SplashWidget(background: _green)));

      expect(_coloredBox(_green), findsOneWidget);
      expect(_coloredBox(_template), findsNothing);
    });

    testWidgets('the overlay\'s flat layer and cover follow it',
        (tester) async {
      await pumpOverlay(tester, _green);

      expect(_coloredBox(_green), findsWidgets);
      expect(_coloredBox(_template), findsNothing);
      final gradients = _linearGradients(tester).toList();
      expect(gradients, contains(equals(LaunchColors.coverFor(_green))),
          reason: 'the cover is the configured colour\'s family');
      expect(gradients,
          contains(equals(LaunchPalette.fromBackground(_green).header)),
          reason: 'the header gradient is derived from it, not a literal');
      await unmount(tester);
    });

    testWidgets('the glow, the rule and the hairline are derived too',
        (tester) async {
      // A light colour: its foreground (black) differs from the template's
      // (white), so a hairline track taken from the build palette would show.
      await pumpOverlay(tester, _cream);
      final palette = LaunchPalette.fromBackground(_cream);

      expect(_linearGradients(tester), contains(equals(palette.strip)));
      expect(_radialGradients(tester).map((g) => g.colors),
          contains(equals(palette.glow)));

      // The long-wait hairline appears after 3 s.
      await tester.pump(const Duration(seconds: 3));
      final bar = tester.widget<LinearProgressIndicator>(
          find.byType(LinearProgressIndicator));
      expect(bar.backgroundColor, palette.hairlineTrack);
      expect(bar.backgroundColor, isNot(LaunchColors.palette.hairlineTrack));
      expect((bar.valueColor as AlwaysStoppedAnimation<Color?>).value,
          palette.accent);
      await unmount(tester);
    });

    testWidgets('no colour of the former brand is on screen', (tester) async {
      await pumpOverlay(tester, _green);
      const legacy = <int>{0xFF7B3FE4, 0xFF26ABF2, 0xFFBF23CD};
      for (final colors in _linearGradients(tester)) {
        for (final c in colors) {
          expect(legacy, isNot(contains(c.toARGB32())));
        }
      }
      for (final g in _radialGradients(tester)) {
        for (final c in g.colors) {
          expect(c.withValues(alpha: 1).toARGB32(), isNot(isIn(legacy)));
        }
      }
      await unmount(tester);
    });

    testWidgets('a light colour gets a dark wordmark and mark, not white',
        (tester) async {
      await pumpOverlay(tester, _cream, wordmark: 'Acme Shop');
      final palette = LaunchPalette.fromBackground(_cream);

      final text = tester.widget<Text>(find.text('Acme Shop'));
      expect(text.style!.color, palette.foreground);
      expect(LaunchPalette.contrastRatio(text.style!.color!, _cream),
          greaterThanOrEqualTo(4.5),
          reason: 'a white wordmark on cream would read as an empty screen');
      final marks = tester.widgetList<SvgPicture>(find.byType(SvgPicture));
      expect(marks, hasLength(2), reason: 'the mark and the sparkle');
      for (final mark in marks) {
        expect(mark.colorFilter,
            ColorFilter.mode(palette.foreground, BlendMode.srcIn));
      }
      await unmount(tester);
    });

    testWidgets('the template colour keeps the white wordmark', (tester) async {
      await pumpOverlay(tester, null, wordmark: 'Acme Shop');

      expect(tester.widget<Text>(find.text('Acme Shop')).style!.color,
          const Color(0xFFFFFFFF));
      expect(LaunchColors.palette,
          LaunchPalette.fromBackground(LaunchColors.background));
      expect(_coloredBox(_template), findsWidgets);
      await unmount(tester);
    });
  });
}
