import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/merchant_palette.dart';
import 'package:syriapharmacy/store_syria/widgets/store_syria_theme.dart';

void main() {
  test('any shop colour can be read as text on both themes\' cards', () {
    for (final brand in [
      const Color(0xFF1A237E),
      const Color(0xFFFFEB3B),
      const Color(0xFF000000),
      const Color(0xFFFFFFFF),
      const Color(0xFF9E9E9E),
    ]) {
      for (final (card, text) in [
        (Colors.white, const Color(0xFF101014)),
        (const Color(0xFF181A2C), const Color(0xFFF5F5FA)),
      ]) {
        final shown = StoreSyriaTheme.readable(brand, card, text);
        expect(MerchantPalette.contrastRatio(shown, card),
            greaterThanOrEqualTo(4.5),
            reason: '$brand on $card');
      }
    }
  });

  test('a colour that already reads is left alone', () {
    expect(
        StoreSyriaTheme.readable(
            const Color(0xFF1A237E), Colors.white, Colors.black),
        const Color(0xFF1A237E));
  });
}
