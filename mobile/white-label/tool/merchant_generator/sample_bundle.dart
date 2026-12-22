import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

/// The synthetic merchant artwork: a complete, valid asset bundle built from
/// the standard library alone.
///
/// It exists twice over: the generator tests build it in memory, and
/// `tool/generate_sample_bundle.dart` writes it to disk so CI can generate,
/// verify and **build** a merchant export instead of only the template
/// (OI-058). Both read this file, so the bytes cannot drift apart.
///
/// Nothing here is a real merchant's art: the pixels are one flat colour per
/// file, derived from a seed, and the mark is a triangle. That is deliberate —
/// the point is a bundle that satisfies every slot of
/// `docs/architecture/TEMPLATE-CONTRACT.md` section 6 (exact sizes, alpha
/// where a platform demands it), not a design.

/// A valid PNG of [width] x [height] (RGBA when [alpha], else RGB), filled with
/// one colour derived from [seed]. Built with the standard library only.
final Map<String, Uint8List> _pngCache = <String, Uint8List>{};

Uint8List pngBytes(int width, int height, {bool alpha = false, int seed = 0}) =>
    _pngCache.putIfAbsent('${width}x$height/$alpha/$seed',
        () => _buildPng(width, height, alpha: alpha, seed: seed));

Uint8List _buildPng(int width, int height,
    {required bool alpha, required int seed}) {
  final channels = alpha ? 4 : 3;
  final row = Uint8List(1 + width * channels);
  for (var x = 0; x < width; x++) {
    final o = 1 + x * channels;
    row[o] = (40 + seed * 37) & 0xff;
    row[o + 1] = (90 + seed * 53) & 0xff;
    row[o + 2] = (150 + seed * 71) & 0xff;
    if (alpha) row[o + 3] = 0xff;
  }
  final raw = BytesBuilder();
  for (var y = 0; y < height; y++) {
    raw.add(row);
  }
  final idat = ZLibCodec(level: 9).encode(raw.toBytes());
  final out = BytesBuilder()
    ..add(const [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
  void chunk(String type, List<int> data) {
    final len = ByteData(4)..setUint32(0, data.length);
    out.add(len.buffer.asUint8List());
    final body = [...type.codeUnits, ...data];
    out.add(body);
    final crc = ByteData(4)..setUint32(0, _crc32(body));
    out.add(crc.buffer.asUint8List());
  }

  final ihdr = ByteData(13)
    ..setUint32(0, width)
    ..setUint32(4, height)
    ..setUint8(8, 8)
    ..setUint8(9, alpha ? 6 : 2)
    ..setUint8(10, 0)
    ..setUint8(11, 0)
    ..setUint8(12, 0);
  chunk('IHDR', ihdr.buffer.asUint8List());
  chunk('IDAT', idat);
  chunk('IEND', const []);
  return out.toBytes();
}

int _crc32(List<int> bytes) {
  var crc = 0xffffffff;
  for (final b in bytes) {
    crc ^= b;
    for (var i = 0; i < 8; i++) {
      crc = (crc & 1) != 0 ? (crc >> 1) ^ 0xedb88320 : crc >> 1;
    }
  }
  return crc ^ 0xffffffff;
}

/// A small single-colour SVG mark whose path differs with [seed], so two
/// merchants never share launch-mark bytes. It carries no identifier.
Uint8List svgMarkBytes(int seed) => Uint8List.fromList(utf8.encode(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" '
    'width="100" height="100">'
    '<path fill="#FFFFFF" d="M ${10 + seed} 10 L 90 ${20 + seed} L 50 90 Z"/>'
    '</svg>\n'));

/// A complete branding set for a synthetic merchant: every required asset
/// slot with files of the exact platform sizes, plus the manifest slot map.
/// [seed] makes the pixels differ between merchants.
class BrandingSet {
  BrandingSet(this.slots, this.files);

  /// `branding.assets` of the manifest.
  final Map<String, Object?> slots;

  /// Bundle-relative path -> bytes.
  final Map<String, List<int>> files;
}

BrandingSet brandingSet(int seed,
    {bool onboarding = false, int logoWidth = 512, bool adaptiveIcon = true}) {
  final files = <String, List<int>>{};
  final slots = <String, Object?>{};

  files['branding/logo.png'] =
      pngBytes(logoWidth, 256, alpha: true, seed: seed);
  slots['app_logo'] = 'branding/logo.png';
  files['branding/logo_white.png'] =
      pngBytes(logoWidth, 256, alpha: true, seed: seed + 10);
  slots['app_logo_white'] = 'branding/logo_white.png';
  files['branding/launch_mark.svg'] = svgMarkBytes(seed);
  slots['launch_mark'] = 'branding/launch_mark.svg';

  const launcher = {
    'mdpi': 48,
    'hdpi': 72,
    'xhdpi': 96,
    'xxhdpi': 144,
    'xxxhdpi': 192
  };
  for (final e in launcher.entries) {
    files['branding/launcher/mipmap-${e.key}/ic_launcher.png'] =
        pngBytes(e.value, e.value, seed: seed + 1);
  }
  slots['launcher_icon_android'] = 'branding/launcher';

  // The adaptive icon's transparent foreground, one file per density (P3-6).
  // Supplied by synthetic merchant A only, so the generator's other path — a
  // merchant with no adaptive layers — is exercised by merchant B.
  const adaptive = {
    'mdpi': 108,
    'hdpi': 162,
    'xhdpi': 216,
    'xxhdpi': 324,
    'xxxhdpi': 432
  };
  if (adaptiveIcon) {
    for (final e in adaptive.entries) {
      files['branding/adaptive/mipmap-${e.key}/ic_launcher_foreground.png'] =
          pngBytes(e.value, e.value, alpha: true, seed: seed + 3);
    }
    slots['adaptive_icon_android'] = 'branding/adaptive';
  }

  const notification = {
    'mdpi': 24,
    'hdpi': 36,
    'xhdpi': 48,
    'xxhdpi': 72,
    'xxxhdpi': 96
  };
  for (final e in notification.entries) {
    files['branding/notification/drawable-${e.key}/notification_icon.png'] =
        pngBytes(e.value, e.value, alpha: true, seed: seed + 2);
  }
  slots['notification_icon_android'] = 'branding/notification';

  const ios = {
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
  for (final e in ios.entries) {
    files['branding/ios_icon/${e.key}'] =
        pngBytes(e.value, e.value, seed: seed + 3);
  }
  slots['app_icon_ios'] = 'branding/ios_icon';

  const splash = {
    'mdpi': (118, 158, 240),
    'hdpi': (177, 237, 360),
    'xhdpi': (236, 316, 480),
    'xxhdpi': (354, 474, 720),
    'xxxhdpi': (472, 632, 960),
  };
  for (final e in splash.entries) {
    files['branding/splash_android/drawable-${e.key}/launch_logo.png'] =
        pngBytes(e.value.$1, e.value.$2, alpha: true, seed: seed + 4);
    files['branding/splash_android/drawable-${e.key}/launch_icon.png'] =
        pngBytes(e.value.$3, e.value.$3, alpha: true, seed: seed + 4);
  }
  slots['splash_android'] = 'branding/splash_android';

  const launch = {
    'LaunchImage.png': (118, 158),
    'LaunchImage@2x.png': (236, 316),
    'LaunchImage@3x.png': (354, 474)
  };
  for (final e in launch.entries) {
    files['branding/splash_ios/${e.key}'] =
        pngBytes(e.value.$1, e.value.$2, alpha: true, seed: seed + 5);
  }
  slots['splash_ios'] = 'branding/splash_ios';

  if (onboarding) {
    for (final n in ['1', '2', '3']) {
      files['branding/onboarding$n.png'] =
          pngBytes(512, 512, alpha: true, seed: seed + 6 + int.parse(n));
      slots['onboarding_$n'] = 'branding/onboarding$n.png';
    }
  }
  return BrandingSet(slots, files);
}
