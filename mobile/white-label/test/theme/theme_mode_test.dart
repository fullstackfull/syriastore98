import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/config/merchant_runtime_config.dart';
import 'package:syriapharmacy/theme/controllers/theme_controller.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// BR-4: the theme is a tri-state — the shopper's choice, the merchant's
/// configured starting point, or the device. Before this the preference was a
/// single bool, so a merchant that configured `system` simply got light.
void main() {
  Future<ThemeController> controller({
    ThemeMode merchant = ThemeMode.light,
    Map<String, Object> stored = const {},
  }) async {
    SharedPreferences.setMockInitialValues(stored);
    final prefs = await SharedPreferences.getInstance();
    final tc =
        ThemeController(sharedPreferences: prefs, defaultThemeMode: merchant);
    // The constructor reads the preference asynchronously.
    await Future<void>.delayed(Duration.zero);
    return tc;
  }

  group('what the merchant configured', () {
    test('a manifest value becomes a mode, and nonsense becomes light', () {
      expect(ThemeController.modeFromBranding('system'), ThemeMode.system);
      expect(ThemeController.modeFromBranding('light'), ThemeMode.light);
      expect(ThemeController.modeFromBranding('dark'), ThemeMode.dark);
      for (final bad in <String?>[null, '', 'DARK', 'auto', 'nonsense']) {
        expect(ThemeController.modeFromBranding(bad), ThemeMode.light,
            reason: '$bad');
      }
      // A document only ever yields the three words, and it also says whether
      // the merchant configured one at all: an absent or unreadable value
      // must NOT start the app following the device, because that is not what
      // the app did before BR-4.
      for (final entry in <String, (bool, ThemeMode)>{
        'system': (true, ThemeMode.system),
        'light': (true, ThemeMode.light),
        'dark': (true, ThemeMode.dark),
        'nonsense': (false, ThemeMode.light),
      }.entries) {
        final branding =
            BrandingTokens.fromJson(<String, Object?>{'theme_mode': entry.key});
        expect(branding.themeModeConfigured, entry.value.$1, reason: entry.key);
        expect(
            ThemeController.modeFromBranding(
                branding.themeModeConfigured ? branding.themeMode : null),
            entry.value.$2,
            reason: entry.key);
      }
      final silent = BrandingTokens.fromJson(const <String, Object?>{});
      expect(silent.themeModeConfigured, isFalse);
      expect(
          ThemeController.modeFromBranding(
              silent.themeModeConfigured ? silent.themeMode : null),
          ThemeMode.light,
          reason: 'a document with no theme_mode keeps the historical start');
    });

    test('it decides the starting mode when the shopper has not chosen',
        () async {
      expect((await controller(merchant: ThemeMode.dark)).themeMode,
          ThemeMode.dark);
      expect((await controller(merchant: ThemeMode.system)).themeMode,
          ThemeMode.system);
      expect((await controller()).themeMode, ThemeMode.light);
    });

    test("the shopper's own choice wins over the merchant's", () async {
      final light = await controller(
          merchant: ThemeMode.dark,
          stored: const {'theme_mode_preference': 'light'});
      expect(light.themeMode, ThemeMode.light);
      expect(light.darkTheme, isFalse);

      final system = await controller(
          merchant: ThemeMode.dark,
          stored: const {'theme_mode_preference': 'system'});
      expect(system.themeMode, ThemeMode.system);
    });
  });

  group('the mode the device is in', () {
    test('system follows the platform brightness', () async {
      final tc = await controller(merchant: ThemeMode.system);
      expect(tc.darkTheme, isFalse, reason: 'light until told otherwise');

      expect(tc.syncPlatformBrightness(Brightness.dark), isTrue,
          reason: 'the answer changed, so listeners are told');
      expect(tc.darkTheme, isTrue);
      expect(tc.syncPlatformBrightness(Brightness.dark), isFalse,
          reason: 'the same brightness changes nothing');
      expect(tc.syncPlatformBrightness(Brightness.light), isTrue);
      expect(tc.darkTheme, isFalse);
    });

    test('an explicit choice ignores the platform', () async {
      for (final mode in <ThemeMode>[ThemeMode.light, ThemeMode.dark]) {
        final tc = await controller(merchant: mode);
        expect(tc.syncPlatformBrightness(Brightness.dark), isFalse,
            reason: '$mode must not follow the device');
        expect(tc.darkTheme, mode == ThemeMode.dark);
      }
    });

    test('MaterialApp gets system only for system', () async {
      expect((await controller(merchant: ThemeMode.system)).materialThemeMode,
          ThemeMode.system);
      // For an explicit choice the resolved data is in the `theme` slot, so
      // Flutter is told to show that slot.
      expect((await controller(merchant: ThemeMode.dark)).materialThemeMode,
          ThemeMode.light);
      expect((await controller(merchant: ThemeMode.light)).materialThemeMode,
          ThemeMode.light);
    });
  });

  group('choosing and persisting', () {
    test('setThemeMode stores the mode and the legacy flag', () async {
      SharedPreferences.setMockInitialValues(<String, Object>{});
      final prefs = await SharedPreferences.getInstance();
      final tc = ThemeController(sharedPreferences: prefs);
      await Future<void>.delayed(Duration.zero);

      var notified = 0;
      tc.addListener(() => notified++);

      tc.setThemeMode(ThemeMode.dark);
      expect(tc.themeMode, ThemeMode.dark);
      expect(tc.darkTheme, isTrue);
      expect(prefs.getString(AppConstants.themeModePreference), 'dark');
      expect(prefs.getBool(AppConstants.theme), isTrue,
          reason: 'the widgets that still read the bool stay right');
      expect(notified, 1);

      tc.setThemeMode(ThemeMode.dark);
      expect(notified, 1, reason: 'the same mode is not an event');

      tc.setThemeMode(ThemeMode.system);
      expect(prefs.getString(AppConstants.themeModePreference), 'system');
      expect(notified, 2);
    });

    test('the toggle flips what is on screen, including from system', () async {
      final tc = await controller(merchant: ThemeMode.system);
      tc.syncPlatformBrightness(Brightness.dark);
      expect(tc.darkTheme, isTrue);

      tc.toggleTheme();
      expect(tc.themeMode, ThemeMode.light,
          reason: 'the shopper pointed at the dark screen and asked for light');
      expect(tc.darkTheme, isFalse);

      tc.toggleTheme();
      expect(tc.themeMode, ThemeMode.dark);
    });

    test('the silent toggle persists without announcing', () async {
      SharedPreferences.setMockInitialValues(<String, Object>{});
      final prefs = await SharedPreferences.getInstance();
      final tc = ThemeController(sharedPreferences: prefs);
      await Future<void>.delayed(Duration.zero);
      var notified = 0;
      tc.addListener(() => notified++);

      tc.toggleThemeSilent();
      expect(tc.darkTheme, isTrue);
      expect(tc.themeMode, ThemeMode.dark);
      expect(prefs.getString(AppConstants.themeModePreference), 'dark');
      expect(notified, 0,
          reason: 'the call sites drive the ripple animation themselves');

      tc.toggleThemeSilent();
      expect(tc.darkTheme, isFalse);
      expect(prefs.getString(AppConstants.themeModePreference), 'light');
    });
  });

  group('the migration from the old bool', () {
    test('a shopper who had chosen dark keeps dark', () async {
      final tc = await controller(
          merchant: ThemeMode.light, stored: const {'theme': true});
      expect(tc.themeMode, ThemeMode.dark);
      expect(tc.darkTheme, isTrue);
      final prefs = await SharedPreferences.getInstance();
      expect(prefs.getString(AppConstants.themeModePreference), 'dark',
          reason: 'the choice is rewritten in the new form, once');
    });

    test('a shopper who had chosen light keeps light, over the merchant',
        () async {
      final tc = await controller(
          merchant: ThemeMode.dark, stored: const {'theme': false});
      expect(tc.themeMode, ThemeMode.light);
    });

    test('nothing stored means the merchant decides', () async {
      expect((await controller(merchant: ThemeMode.system)).themeMode,
          ThemeMode.system);
    });

    test('the new key wins over the old bool', () async {
      final tc = await controller(stored: const {
        'theme': true,
        'theme_mode_preference': 'system',
      });
      expect(tc.themeMode, ThemeMode.system);
    });

    test('an unreadable stored value falls back to the merchant', () async {
      final tc = await controller(
          merchant: ThemeMode.dark,
          stored: const {'theme_mode_preference': 'nonsense'});
      expect(tc.themeMode, ThemeMode.dark);
    });
  });
}
