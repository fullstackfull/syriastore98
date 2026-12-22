/// The type families compiled into the app, named where **both** the app and
/// the generator can read them (BR-11).
///
/// This file must stay free of Flutter imports. `tool/merchant_generator`
/// refuses a manifest that asks for a family the app does not carry, and the
/// generator runs under the plain Dart VM, where `dart:ui` does not exist — so
/// the list cannot live next to anything that needs a `Color`. A test starts
/// the tools with the Dart VM to keep that true
/// (`test/generator/cli_runs_on_dart_vm_test.dart`).
abstract final class BundledFonts {
  /// Exactly what `pubspec.yaml` declares. A value outside this set cannot be
  /// drawn, so it is refused rather than silently falling back inside Flutter
  /// (which would show the platform font and look like a defect).
  static const Set<String> families = <String>{
    'IBM_Plex_Sans_Arabic',
    'Tajawal',
  };

  /// What the template is set in, and the fallback for everything else.
  static const String templateFamily = 'IBM_Plex_Sans_Arabic';

  static bool isBundled(String? family) =>
      family != null && families.contains(family);
}
