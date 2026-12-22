import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// No brand colour may be compiled into the reusable theme again (D-023,
/// OI-057): the chrome palette is derived from the merchant's configuration at
/// startup. Colour literals are allowed only where they mean a state, not an
/// identity — `lib/theme/functional_colors.dart` — and for white, black and
/// transparent.
void main() {
  final hex = RegExp(r'0x[0-9a-fA-F]{8}');

  /// The eight hex digits of pure white, pure black and fully transparent:
  /// not identity.
  const allowed = <String>{'FFFFFFFF', 'FF000000', '00000000'};
  String digits(String literal) => literal.substring(2).toUpperCase();

  test('lib/theme carries no brand colour literal', () {
    final offenders = <String>[];
    for (final file in Directory('lib/theme')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart'))) {
      if (file.path.endsWith('functional_colors.dart')) continue;
      final lines = file.readAsLinesSync();
      for (var i = 0; i < lines.length; i++) {
        for (final match in hex.allMatches(lines[i])) {
          if (allowed.contains(digits(match.group(0)!))) continue;
          offenders.add('${file.path}:${i + 1}');
        }
      }
    }
    expect(offenders, isEmpty,
        reason: 'a colour literal belongs in the merchant palette or in '
            'FunctionalColors: $offenders');
  });

  test('the palette and the state colours are the only colour sources', () {
    final theme = File('lib/theme/light_theme.dart').readAsStringSync() +
        File('lib/theme/dark_theme.dart').readAsStringSync();
    expect(theme, contains('themePalette('),
        reason: 'both themes build from the palette');
    expect(theme.contains('BrandColors.primary'), isFalse,
        reason: 'a theme uses the palette it was given, not the global one, '
            'so a colour published at runtime reaches it');
    for (final functional in <String>[
      'FunctionalColors.success',
      'FunctionalColors.danger',
    ]) {
      expect(theme, contains(functional));
    }
  });

  test('the palette itself only hard-codes documented functional colours', () {
    final palette =
        File('lib/core/config/merchant_palette.dart').readAsLinesSync();
    final found = <String>[];
    for (var i = 0; i < palette.length; i++) {
      for (final match in hex.allMatches(palette[i])) {
        final value = digits(match.group(0)!);
        if (allowed.contains(value)) continue;
        // The rating amber, named and justified in the file.
        if (value == 'FFF5A623') continue;
        found.add('${i + 1}: $value');
      }
    }
    expect(found, isEmpty, reason: 'unexplained colour literals: $found');
  });
}
