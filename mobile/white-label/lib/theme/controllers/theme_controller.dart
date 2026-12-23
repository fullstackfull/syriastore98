import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Which theme the app shows, and who decided it (BR-4).
///
/// Three states, not a flag: the shopper can pick light or dark, or leave it
/// to the device — and a merchant can configure the starting point in its
/// manifest (`branding.theme_mode`). Until BR-4 the preference was a single
/// bool, so `system` had no meaning and a merchant that asked for it got
/// light.
///
/// The persisted value moved from the legacy bool (`AppConstants.theme`) to a
/// string (`AppConstants.themeModePreference`). The bool is still read once,
/// so a shopper who had chosen dark keeps dark after the update, and it is
/// kept in step afterwards for the code that still reads it.
class ThemeController with ChangeNotifier {
  final SharedPreferences? sharedPreferences;

  /// What the merchant configured, used until the shopper chooses for
  /// themselves (`system`, `light` or `dark` in the manifest).
  final ThemeMode defaultThemeMode;

  ThemeController({
    required this.sharedPreferences,
    this.defaultThemeMode = ThemeMode.light,
  }) {
    _mode = defaultThemeMode;
    _darkTheme = _mode == ThemeMode.dark;
    _loadCurrentTheme();
  }

  ThemeMode _mode = ThemeMode.light;
  bool _darkTheme = false;

  /// The mode in force: what the shopper chose, else what the merchant asked.
  ThemeMode get themeMode => _mode;

  /// Whether the dark palette is the one to draw **when the caller cannot ask
  /// the platform** (the splash sequence, and the many widgets that already
  /// read this flag). With [ThemeMode.system] it answers with the platform's
  /// current brightness.
  bool get darkTheme => _darkTheme;

  /// The platform brightness the `system` mode follows. Updated by the widget
  /// layer, which is the only place that can see it.
  Brightness _platformBrightness = Brightness.light;

  /// Tells the controller what the platform is showing, so [darkTheme] can
  /// answer for `system` too. Returns true when that changed the answer.
  bool syncPlatformBrightness(Brightness brightness) {
    if (_platformBrightness == brightness) return false;
    _platformBrightness = brightness;
    final resolved = _resolveDark();
    if (resolved == _darkTheme) return false;
    _darkTheme = resolved;
    notifyListeners();
    return true;
  }

  /// What to hand `MaterialApp.themeMode`.
  ///
  /// `system` is passed through, so Flutter follows the device. For an
  /// explicit choice the resolved `ThemeData` is already in the `theme` slot
  /// (the animated switcher owns it, so the ripple keeps working), and
  /// [ThemeMode.light] means "show that slot".
  ThemeMode get materialThemeMode =>
      _mode == ThemeMode.system ? ThemeMode.system : ThemeMode.light;

  bool _resolveDark() => switch (_mode) {
        ThemeMode.dark => true,
        ThemeMode.light => false,
        ThemeMode.system => _platformBrightness == Brightness.dark,
      };

  /// The shopper picked a mode. Persisted and announced.
  void setThemeMode(ThemeMode mode) {
    if (mode == _mode) return;
    _mode = mode;
    _darkTheme = _resolveDark();
    _persist();
    notifyListeners();
  }

  /// Flips between light and dark (the switch in the menu). A `system`
  /// preference becomes the opposite of what is on screen, which is what the
  /// shopper is pointing at.
  void toggleTheme() {
    setThemeMode(_darkTheme ? ThemeMode.light : ThemeMode.dark);
  }

  /// Flips and persists WITHOUT notifying listeners (the two call sites drive
  /// the ripple animation themselves and must not rebuild `ThemeProvider`).
  void toggleThemeSilent() {
    _mode = _darkTheme ? ThemeMode.light : ThemeMode.dark;
    _darkTheme = _mode == ThemeMode.dark;
    _persist();
  }

  void _persist() {
    final prefs = sharedPreferences;
    if (prefs == null) return;
    prefs.setString(AppConstants.themeModePreference, _mode.name);
    // The legacy bool stays in step: other code and older builds read it.
    prefs.setBool(AppConstants.theme, _darkTheme);
  }

  void _loadCurrentTheme() async {
    final prefs = sharedPreferences;
    if (prefs == null) return;
    final stored = prefs.getString(AppConstants.themeModePreference);
    final mode = _parseMode(stored);
    if (mode != null) {
      _mode = mode;
    } else {
      // Nothing stored under the new key: a shopper who had chosen dark in an
      // earlier build keeps it, and anyone else starts where the merchant
      // asked. The choice is then written in the new form.
      final legacy = prefs.getBool(AppConstants.theme);
      _mode = legacy == null
          ? defaultThemeMode
          : (legacy ? ThemeMode.dark : ThemeMode.light);
      if (legacy != null) {
        prefs.setString(AppConstants.themeModePreference, _mode.name);
      }
    }
    _darkTheme = _resolveDark();
    notifyListeners();
  }

  static ThemeMode? _parseMode(String? value) => switch (value) {
        'system' => ThemeMode.system,
        'light' => ThemeMode.light,
        'dark' => ThemeMode.dark,
        _ => null,
      };

  /// `branding.theme_mode` of the merchant's runtime document.
  static ThemeMode modeFromBranding(String? value) =>
      _parseMode(value) ?? ThemeMode.light;

  Color? selectedPrimaryColor;
  Color? selectedSecondaryColor;

  void setThemeColor({Color? primaryColor, Color? secondaryColor}) {
    selectedPrimaryColor = primaryColor;
    selectedSecondaryColor = secondaryColor;

    notifyListeners();
  }
}
