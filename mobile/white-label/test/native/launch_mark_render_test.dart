import 'dart:typed_data';
import 'dart:ui' as ui;

import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter_svg/flutter_svg.dart';
import 'package:flutter_test/flutter_test.dart';

/// The launch mark and its accent are opened by the app through flutter_svg
/// (`SvgPicture.asset`). This renders them with the real package over a black
/// background and reads the pixels back: the vector parses, paints something,
/// and everything it paints is white (single flat colour, antialiasing aside).
void main() {
  for (final name in ['butterfly_mono_white.svg', 'sparkle.svg']) {
    testWidgets('flutter_svg paints $name in white only', (tester) async {
      final key = GlobalKey();
      await tester.pumpWidget(
        Directionality(
          textDirection: TextDirection.ltr,
          child: Center(
            child: RepaintBoundary(
              key: key,
              child: ColoredBox(
                color: const Color(0xFF000000),
                child: SvgPicture.asset(
                  'assets/launch/$name',
                  width: 100,
                  height: 100,
                  fit: BoxFit.contain,
                ),
              ),
            ),
          ),
        ),
      );
      // The asset loads and parses off the test clock.
      for (var i = 0; i < 20; i++) {
        await tester.runAsync(
            () => Future<void>.delayed(const Duration(milliseconds: 50)));
        await tester.pump();
      }
      expect(tester.takeException(), isNull);

      final boundary =
          key.currentContext!.findRenderObject() as RenderRepaintBoundary;
      final ui.Image image = (await tester.runAsync(() => boundary.toImage()))!;
      final ByteData? raw =
          await tester.runAsync<ByteData?>(() => image.toByteData());
      final ByteData data = raw!;
      var painted = 0;
      var tinted = 0;
      for (var i = 0; i < data.lengthInBytes; i += 4) {
        final r = data.getUint8(i);
        final g = data.getUint8(i + 1);
        final b = data.getUint8(i + 2);
        if (r > 8 || g > 8 || b > 8) painted++;
        // over black, white at any coverage is a grey: the channels agree
        if ((r - g).abs() > 2 || (g - b).abs() > 2) tinted++;
      }
      final total = image.width * image.height;
      expect(painted, greaterThan(total ~/ 10),
          reason: '$name must paint a visible share of its box');
      expect(tinted, 0, reason: '$name must paint no colour other than white');
    });
  }
}
