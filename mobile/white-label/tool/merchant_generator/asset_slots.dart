/// How a pixel format may treat the alpha channel.
enum AlphaRule {
  /// Either.
  any,

  /// The PNG must have an alpha channel (transparent art).
  required,

  /// The PNG must have none (an iOS app icon is rejected by the App Store
  /// when it has transparency).
  forbidden,
}

/// The format a slot file must have.
enum AssetKind {
  /// A PNG, checked for structure, size and alpha (`png_info.dart`).
  png,

  /// A small, well-formed, inert SVG (`svg_info.dart`).
  svg,
}

/// One file of an asset slot.
class AssetFile {
  const AssetFile({
    required this.relativePath,
    required this.destinations,
    this.kind = AssetKind.png,
    this.width,
    this.height,
    this.minLongSide,
    this.alpha = AlphaRule.any,
  });

  /// The format the file must have; size and alpha rules apply to PNG only.
  final AssetKind kind;

  /// Path inside the slot's bundle directory; empty for a single-file slot.
  final String relativePath;

  /// Where the file is written in the source tree (more than one when the
  /// template reads the same art under several names).
  final List<String> destinations;

  /// Exact pixel size, when the platform fixes it.
  final int? width;
  final int? height;

  /// Minimum length of the longer side, for art that is scaled by the app.
  final int? minLongSide;
  final AlphaRule alpha;
}

/// A manifest asset slot (`branding.assets.<name>`).
class AssetSlot {
  const AssetSlot({
    required this.name,
    required this.files,
    required this.isDirectory,
    required this.requiredForExport,
  });

  final String name;
  final List<AssetFile> files;

  /// True when the manifest value names a directory laid out like [files]'
  /// relative paths; false when it names a single file.
  final bool isDirectory;

  /// A slot without which an export would ship the template's neutral art in a
  /// visible place (launcher, splash, logo): the manifest must provide it.
  final bool requiredForExport;
}

const Map<String, int> _launcherPx = {
  'mdpi': 48,
  'hdpi': 72,
  'xhdpi': 96,
  'xxhdpi': 144,
  'xxxhdpi': 192,
};
// The adaptive icon's foreground canvas is 108dp at each density; the launcher
// shows about the central 72dp and guarantees the inner 66dp (P3-6).
const Map<String, int> _adaptiveForegroundPx = {
  'mdpi': 108,
  'hdpi': 162,
  'xhdpi': 216,
  'xxhdpi': 324,
  'xxxhdpi': 432,
};
const Map<String, int> _notificationPx = {
  'mdpi': 24,
  'hdpi': 36,
  'xhdpi': 48,
  'xxhdpi': 72,
  'xxxhdpi': 96,
};
// (logo width, logo height, icon side) per density.
const Map<String, (int, int, int)> _splashPx = {
  'mdpi': (118, 158, 240),
  'hdpi': (177, 237, 360),
  'xhdpi': (236, 316, 480),
  'xxhdpi': (354, 474, 720),
  'xxxhdpi': (472, 632, 960),
};

/// The 21 files `AppIcon.appiconset/Contents.json` names.
const Map<String, int> iosIconPx = {
  'Icon-App-20x20@1x.png': 20,
  'Icon-App-20x20@2x.png': 40,
  'Icon-App-20x20@3x.png': 60,
  'Icon-App-29x29@1x.png': 29,
  'Icon-App-29x29@2x.png': 58,
  'Icon-App-29x29@3x.png': 87,
  'Icon-App-40x40@1x.png': 40,
  'Icon-App-40x40@2x.png': 80,
  'Icon-App-40x40@3x.png': 120,
  'Icon-App-50x50@1x.png': 50,
  'Icon-App-50x50@2x.png': 100,
  'Icon-App-57x57@1x.png': 57,
  'Icon-App-57x57@2x.png': 114,
  'Icon-App-60x60@2x.png': 120,
  'Icon-App-60x60@3x.png': 180,
  'Icon-App-72x72@1x.png': 72,
  'Icon-App-72x72@2x.png': 144,
  'Icon-App-76x76@1x.png': 76,
  'Icon-App-76x76@2x.png': 152,
  'Icon-App-83.5x83.5@2x.png': 167,
  'Icon-App-1024x1024@1x.png': 1024,
};

const String _res = 'android/app/src/main/res';
const String _iconSet = 'ios/Runner/Assets.xcassets/AppIcon.appiconset';
const String _launchSet = 'ios/Runner/Assets.xcassets/LaunchImage.imageset';

/// Every slot, with the exact files and sizes the platforms need
/// (docs/architecture/TEMPLATE-CONTRACT.md section 6). The Store Syria platform
/// produces these sets from the merchant's uploaded artwork; the generator
/// only validates and places them.
final Map<String, AssetSlot> assetSlots = <String, AssetSlot>{
  'app_logo': const AssetSlot(
    name: 'app_logo',
    isDirectory: false,
    requiredForExport: true,
    files: [
      AssetFile(
        relativePath: '',
        destinations: [
          'assets/images/logo.png',
          'assets/images/logo_splash.png',
          'assets/images/logo_with_name.png',
        ],
        minLongSide: 500,
        alpha: AlphaRule.required,
      ),
    ],
  ),
  'app_logo_white': const AssetSlot(
    name: 'app_logo_white',
    isDirectory: false,
    requiredForExport: true,
    files: [
      AssetFile(
        relativePath: '',
        destinations: ['assets/images/logo_with_name_white.png'],
        minLongSide: 500,
        alpha: AlphaRule.required,
      ),
    ],
  ),
  // The in-app launch hand-over and the Home header draw this vector. The
  // template's sparkle next to it is a neutral decoration and stays.
  'launch_mark': const AssetSlot(
    name: 'launch_mark',
    isDirectory: false,
    requiredForExport: true,
    files: [
      AssetFile(
        relativePath: '',
        destinations: ['assets/launch/butterfly_mono_white.svg'],
        kind: AssetKind.svg,
      ),
    ],
  ),
  'launcher_icon_android': AssetSlot(
    name: 'launcher_icon_android',
    isDirectory: true,
    requiredForExport: true,
    files: [
      for (final e in _launcherPx.entries)
        AssetFile(
          relativePath: 'mipmap-${e.key}/ic_launcher.png',
          destinations: [
            '$_res/mipmap-${e.key}/ic_launcher.png',
            '$_res/mipmap-${e.key}/launcher_icon.png',
          ],
          width: e.value,
          height: e.value,
        ),
    ],
  ),
  // OPTIONAL on purpose. A merchant that supplies no adaptive foreground has
  // the adaptive icon REMOVED from its export, so Android falls back to that
  // merchant's own legacy bitmaps instead of drawing the template's neutral
  // mark on every device since Android 8 (P3-6).
  'adaptive_icon_android': AssetSlot(
    name: 'adaptive_icon_android',
    isDirectory: true,
    requiredForExport: false,
    files: [
      for (final e in _adaptiveForegroundPx.entries)
        AssetFile(
          relativePath: 'mipmap-${e.key}/ic_launcher_foreground.png',
          destinations: ['$_res/mipmap-${e.key}/ic_launcher_foreground.png'],
          width: e.value,
          height: e.value,
          alpha: AlphaRule.required,
        ),
    ],
  ),
  'notification_icon_android': AssetSlot(
    name: 'notification_icon_android',
    isDirectory: true,
    requiredForExport: true,
    files: [
      for (final e in _notificationPx.entries)
        AssetFile(
          relativePath: 'drawable-${e.key}/notification_icon.png',
          destinations: ['$_res/drawable-${e.key}/notification_icon.png'],
          width: e.value,
          height: e.value,
          alpha: AlphaRule.required,
        ),
    ],
  ),
  'app_icon_ios': AssetSlot(
    name: 'app_icon_ios',
    isDirectory: true,
    requiredForExport: true,
    files: [
      for (final e in iosIconPx.entries)
        AssetFile(
          relativePath: e.key,
          destinations: ['$_iconSet/${e.key}'],
          width: e.value,
          height: e.value,
          alpha: AlphaRule.forbidden,
        ),
    ],
  ),
  'splash_android': AssetSlot(
    name: 'splash_android',
    isDirectory: true,
    requiredForExport: true,
    files: [
      for (final e in _splashPx.entries) ...[
        AssetFile(
          relativePath: 'drawable-${e.key}/launch_logo.png',
          destinations: ['$_res/drawable-${e.key}/launch_logo.png'],
          width: e.value.$1,
          height: e.value.$2,
          alpha: AlphaRule.required,
        ),
        AssetFile(
          relativePath: 'drawable-${e.key}/launch_icon.png',
          destinations: ['$_res/drawable-${e.key}/launch_icon.png'],
          width: e.value.$3,
          height: e.value.$3,
          alpha: AlphaRule.required,
        ),
      ],
    ],
  ),
  'splash_ios': AssetSlot(
    name: 'splash_ios',
    isDirectory: true,
    requiredForExport: true,
    files: [
      for (final e in const {
        'LaunchImage.png': (118, 158),
        'LaunchImage@2x.png': (236, 316),
        'LaunchImage@3x.png': (354, 474),
      }.entries)
        AssetFile(
          relativePath: e.key,
          destinations: ['$_launchSet/${e.key}'],
          width: e.value.$1,
          height: e.value.$2,
          alpha: AlphaRule.required,
        ),
    ],
  ),
  for (final n in const {'1': 'one', '2': 'two', '3': 'three'}.entries)
    'onboarding_${n.key}': AssetSlot(
      name: 'onboarding_${n.key}',
      isDirectory: false,
      requiredForExport: false,
      files: [
        AssetFile(
          relativePath: '',
          destinations: ['assets/images/onboarding_image_${n.value}.png'],
          minLongSide: 512,
        ),
      ],
    ),
};

/// Slot names, in the order the manifest documents them.
List<String> get assetSlotNames => assetSlots.keys.toList();

/// Slots every export must fill.
List<String> get requiredAssetSlots => [
      for (final s in assetSlots.values)
        if (s.requiredForExport) s.name,
    ];
