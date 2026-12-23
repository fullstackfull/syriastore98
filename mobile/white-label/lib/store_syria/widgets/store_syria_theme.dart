import 'package:flutter/material.dart';
import 'package:syriapharmacy/core/config/merchant_palette.dart';

/// The app's theme with the shop's colour made readable where these screens
/// use it as text: a dark brand colour cannot be read on the dark theme's
/// cards, nor a light one on white. Filled buttons keep the exact colour.
class StoreSyriaTheme extends StatelessWidget {
  const StoreSyriaTheme({super.key, required this.builder});
  final WidgetBuilder builder;

  /// [colour], moved towards [text] until it reads on [surface].
  static Color readable(Color colour, Color surface, Color text) {
    for (var step = 0; step <= 20; step++) {
      final tried = Color.lerp(colour, text, step / 20)!;
      if (MerchantPalette.contrastRatio(tried, surface) >= 4.5) return tried;
    }
    return text;
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Theme(
      data: theme.copyWith(
        colorScheme: scheme.copyWith(
            primary: readable(
                theme.primaryColor, theme.cardColor, scheme.onSurface)),
        chipTheme: theme.chipTheme.copyWith(
          selectedColor: theme.primaryColor,
          checkmarkColor: scheme.onPrimary,
          labelStyle: theme.textTheme.labelLarge?.copyWith(
              color: WidgetStateColor.resolveWith(
                  (states) => states.contains(WidgetState.selected)
                      ? scheme.onPrimary
                      : states.contains(WidgetState.disabled)
                          ? scheme.onSurface.withValues(alpha: .5)
                          : scheme.onSurface)),
        ),
      ),
      child: Builder(builder: builder),
    );
  }
}
