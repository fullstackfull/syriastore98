import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';

import '../../tool/merchant_generator/asset_slots.dart';
import '../../tool/merchant_generator/assets_transform.dart';
import '../../tool/merchant_generator/file_tree.dart';
import '../../tool/merchant_generator/generator.dart';
import '../../tool/merchant_generator/svg_info.dart';
import 'real_template.dart';
import 'synthetic_merchants.dart';

List<GeneratorTransform> get _assetsOnly => [...genericTransforms, applyAssets];

// The asset transform alone writes nothing platform specific.
final _scan = descriptorScanning(const []);

GenerationResult run(SyntheticMerchant m,
        {Map<String, Object?>? manifest, FileTree? template}) =>
    generateReal(m,
        manifest: manifest,
        transforms: _assetsOnly,
        descriptor: _scan,
        template: template);

/// [m] with some bundle files replaced (or removed with null).
SyntheticMerchant withBundle(
    SyntheticMerchant m, Map<String, List<int>?> edit) {
  final bundle = m.bundleCopy();
  edit.forEach((k, v) {
    if (v == null) {
      bundle.remove(k);
    } else {
      bundle[k] = v;
    }
  });
  return SyntheticMerchant(
      name: m.name,
      manifest: m.manifestCopy(),
      bundle: bundle,
      identifiers: m.identifiers);
}

List<String> codes(GenerationResult r) =>
    r.issues.errors.map((i) => i.code).toList();

void main() {
  final acme = acmeMerchant();
  final bravo = bravoMerchant();
  final outA = run(acme);
  final outB = run(bravo);

  String? slotBase(String slot) =>
      ((acme.manifest['branding']! as Map)['assets']! as Map)[slot] as String?;

  test('both synthetic merchants generate', () {
    expect(outA.issues.errors, isEmpty);
    expect(outB.issues.errors, isEmpty);
  });

  group('placement', () {
    test('every file of every slot lands, byte for byte, at every destination',
        () {
      var placed = 0;
      for (final slot in assetSlots.values) {
        final base = slotBase(slot.name);
        if (base == null) continue;
        for (final file in slot.files) {
          final source = acme
              .bundle[slot.isDirectory ? '$base/${file.relativePath}' : base]!;
          for (final dest in file.destinations) {
            expect(outA.tree!.bytes(dest), source, reason: dest);
            placed++;
          }
        }
      }
      // 3 logo + 1 white logo + 1 launch mark + 10 launcher
      // + 5 adaptive foregrounds + 5 notification + 21 iOS icons
      // + 10 Android splash + 3 iOS launch + 3 onboarding
      expect(placed, 3 + 1 + 1 + 10 + 5 + 5 + 21 + 10 + 3 + 3);
    });

    test('no file a required slot targets keeps the template\'s bytes', () {
      for (final name in requiredAssetSlots) {
        for (final file in assetSlots[name]!.files) {
          for (final dest in file.destinations) {
            expect(outA.tree!.hashOf(dest), isNot(realTemplate.hashOf(dest)),
                reason: '$name -> $dest still carries the template art');
          }
        }
      }
    });

    test('the template destinations all exist (no slot writes a new file)', () {
      for (final slot in assetSlots.values) {
        for (final file in slot.files) {
          for (final dest in file.destinations) {
            expect(realTemplate.has(dest), isTrue, reason: dest);
          }
        }
      }
    });

    test('an omitted optional slot keeps the neutral template art', () {
      for (final dest in [
        'assets/images/onboarding_image_one.png',
        'assets/images/onboarding_image_two.png',
        'assets/images/onboarding_image_three.png',
      ]) {
        expect(outB.tree!.hashOf(dest), realTemplate.hashOf(dest),
            reason: dest);
        expect(outA.tree!.hashOf(dest), isNot(realTemplate.hashOf(dest)),
            reason: dest);
      }
    });

    test('the Xcode asset catalogue descriptions are not touched', () {
      for (final p
          in realTemplate.paths.where((p) => p.endsWith('Contents.json'))) {
        expect(outA.tree!.hashOf(p), realTemplate.hashOf(p), reason: p);
      }
    });

    test('only image files change', () {
      final changed = outA.changedFiles
          .where((p) =>
              !p.startsWith('white_label/') &&
              !const {
                'pubspec.yaml',
                'assets/config/merchant.json',
                'merchant-export.json',
                'merchant.manifest.json',
                'BUILD-INSTRUCTIONS.md',
              }.contains(p))
          .toList();
      expect(changed, isNotEmpty);
      bool isImage(String p) => p.endsWith('.png') || p.endsWith('.svg');
      expect(changed.every(isImage), isTrue,
          reason: changed.where((p) => !isImage(p)).join(', '));
    });

    test('the two merchants end up with different art everywhere it is set',
        () {
      for (final dest in [
        'assets/images/logo.png',
        'assets/images/logo_with_name_white.png',
        'assets/launch/butterfly_mono_white.svg',
        'android/app/src/main/res/mipmap-mdpi/ic_launcher.png',
        'ios/Runner/Assets.xcassets/AppIcon.appiconset/Icon-App-1024x1024@1x.png',
        'ios/Runner/Assets.xcassets/LaunchImage.imageset/LaunchImage.png',
      ]) {
        expect(outA.tree!.hashOf(dest), isNot(outB.tree!.hashOf(dest)),
            reason: dest);
      }
    });

    test('is deterministic and leaves the template alone', () {
      final before = realTemplate.contentHash();
      final again = run(acme);
      expect(again.tree!.contentHash(), outA.tree!.contentHash());
      expect(realTemplate.contentHash(), before);
    });

    test('the bundle itself is not exported', () {
      expect(outA.tree!.paths.where((p) => p.startsWith('branding/')), isEmpty);
      expect(outA.tree!.paths.where((p) => p.startsWith('firebase/')), isEmpty);
    });
  });

  group('what the merchant supplied is checked', () {
    String slotFile(String slot, String rel) => '${slotBase(slot)}/$rel';

    test('a missing file of a directory slot', () {
      final r = run(withBundle(
          acme, {slotFile('app_icon_ios', 'Icon-App-76x76@2x.png'): null}));
      expect(r.tree, isNull);
      expect(codes(r), ['asset_missing']);
      expect(r.issues.errors.single.message, contains('Icon-App-76x76@2x.png'));
    });

    test('a missing single-file slot', () {
      expect(codes(run(withBundle(acme, {'branding/logo.png': null}))),
          ['asset_missing']);
    });

    test('a file that is not a PNG', () {
      final r = run(withBundle(acme, {
        'branding/logo.png':
            utf8.encode('<svg xmlns="http://www.w3.org/2000/svg"/>')
      }));
      expect(codes(r), ['asset_invalid']);
    });

    group('the launch mark (an SVG slot)', () {
      const mark = 'assets/launch/butterfly_mono_white.svg';

      test('replaces the template mark and leaves the sparkle alone', () {
        expect(outA.tree!.bytes(mark), acme.bundle['branding/launch_mark.svg']);
        expect(outA.tree!.hashOf(mark), isNot(realTemplate.hashOf(mark)));
        expect(outA.tree!.hashOf(mark), isNot(outB.tree!.hashOf(mark)));
        expect(outA.tree!.hashOf('assets/launch/sparkle.svg'),
            realTemplate.hashOf('assets/launch/sparkle.svg'));
      });

      test('a PNG is not a launch mark', () {
        final r = run(withBundle(acme, {
          'branding/launch_mark.svg': pngBytes(512, 512, alpha: true),
        }));
        expect(codes(r), ['asset_invalid']);
        expect(r.issues.errors.single.field, 'branding.assets.launch_mark');
      });

      test('an SVG that runs code or links out is refused, naming the reason',
          () {
        final r = run(withBundle(acme, {
          'branding/launch_mark.svg': utf8.encode(
              '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1">'
              '<script>run()</script></svg>'),
        }));
        expect(codes(r), ['asset_invalid']);
        expect(r.issues.errors.single.message, contains('script'));
      });

      test('a PNG is still refused where a PNG slot is expected', () {
        final r = run(withBundle(acme, {
          'branding/logo.png': acme.bundle['branding/launch_mark.svg']!,
        }));
        expect(codes(r), ['asset_invalid']);
      });

      test('an oversized SVG is refused', () {
        final r = run(withBundle(acme, {
          'branding/launch_mark.svg': Uint8List(maxSvgBytes + 1),
        }));
        expect(codes(r), ['asset_too_large']);
      });

      test('a missing file is reported like any other slot file', () {
        expect(codes(run(withBundle(acme, {'branding/launch_mark.svg': null}))),
            ['asset_missing']);
      });
    });

    test('a corrupted PNG', () {
      final good = Uint8List.fromList(pngBytes(512, 256, alpha: true, seed: 1));
      good[30] ^= 0xff;
      expect(codes(run(withBundle(acme, {'branding/logo.png': good}))),
          ['asset_invalid']);
    });

    test('an icon of the wrong size names the sizes', () {
      final r = run(withBundle(acme, {
        slotFile('app_icon_ios', 'Icon-App-1024x1024@1x.png'):
            pngBytes(1023, 1023),
      }));
      expect(codes(r), ['asset_size_mismatch']);
      expect(r.issues.errors.single.message, contains('1023x1023'));
      expect(r.issues.errors.single.message, contains('1024x1024'));
    });

    test('a non-square launcher icon', () {
      final r = run(withBundle(acme, {
        slotFile('launcher_icon_android', 'mipmap-xhdpi/ic_launcher.png'):
            pngBytes(96, 95),
      }));
      expect(codes(r), ['asset_size_mismatch']);
    });

    test('a logo below the minimum size', () {
      final r = run(withBundle(
          acme, {'branding/logo.png': pngBytes(300, 200, alpha: true)}));
      expect(codes(r), ['asset_too_small']);
    });

    test('one pixel below the minimum is too small', () {
      for (final slot in ['branding/logo.png', 'branding/logo_white.png']) {
        final r =
            run(withBundle(acme, {slot: pngBytes(499, 499, alpha: true)}));
        expect(codes(r), ['asset_too_small'], reason: slot);
      }
    });

    test('a logo of exactly the minimum long side is accepted', () {
      final r = run(withBundle(
          acme, {'branding/logo.png': pngBytes(500, 10, alpha: true)}));
      expect(r.issues.errors, isEmpty);
    });

    test('an opaque logo where transparency is required', () {
      final r =
          run(withBundle(acme, {'branding/logo.png': pngBytes(512, 256)}));
      expect(codes(r), ['asset_alpha_required']);
    });

    test('an opaque notification icon', () {
      final r = run(withBundle(acme, {
        slotFile('notification_icon_android',
            'drawable-mdpi/notification_icon.png'): pngBytes(24, 24),
      }));
      expect(codes(r), ['asset_alpha_required']);
    });

    test('an iOS icon with transparency is refused', () {
      final r = run(withBundle(acme, {
        slotFile('app_icon_ios', 'Icon-App-20x20@1x.png'):
            pngBytes(20, 20, alpha: true),
      }));
      expect(codes(r), ['asset_alpha_forbidden']);
    });

    test('an oversized file is refused before it is parsed', () {
      final r = run(withBundle(
          acme, {'branding/logo.png': Uint8List(maxAssetBytes + 1)}));
      expect(codes(r), ['asset_too_large']);
    });

    test('every problem is reported at once, with the slot as the field', () {
      final r = run(withBundle(acme, {
        'branding/logo.png': pngBytes(300, 200, alpha: true),
        slotFile('app_icon_ios', 'Icon-App-20x20@1x.png'): pngBytes(21, 21),
      }));
      expect(
          r.issues.errors.map((i) => i.field),
          containsAll(
              ['branding.assets.app_logo', 'branding.assets.app_icon_ios']));
    });

    test('a template without the file to replace is a template defect', () {
      final t = FileTree.from(realTemplate)
        ..delete('assets/images/logo_splash.png');
      final r = run(acme, template: t);
      expect(codes(r), ['template_file_missing']);
    });

    test('a required slot missing from the manifest is refused up front', () {
      for (final slot in requiredAssetSlots) {
        final m = acme.manifestCopy();
        ((m['branding'] as Map)['assets'] as Map).remove(slot);
        final r = run(acme, manifest: m);
        expect(r.tree, isNull, reason: slot);
        expect(
            r.issues.errors.map((i) => i.code), contains('asset_slot_required'),
            reason: slot);
      }
    });

    test('a manifest without a branding section lacks every required slot', () {
      final m = acme.manifestCopy()..remove('branding');
      final r = run(acme, manifest: m);
      expect(
          r.issues.errors.where((i) => i.code == 'asset_slot_required').length,
          requiredAssetSlots.length);
    });

    test('an unknown slot name is refused', () {
      final m = acme.manifestCopy();
      ((m['branding'] as Map)['assets'] as Map)['wallpaper'] =
          'branding/logo.png';
      expect(run(acme, manifest: m).issues.errors.map((i) => i.code),
          contains('asset_slot_unknown'));
    });
  });

  group('files the manifest does not use', () {
    test('are reported as warnings and never exported', () {
      final r = run(withBundle(acme, {
        'branding/extra.png': pngBytes(10, 10),
        'notes.txt': utf8.encode('hello'),
      }));
      expect(r.issues.errors, isEmpty);
      final warned = r.issues
          .where((i) => i.severity == ConfigSeverity.warning)
          .map((i) => i.field)
          .toList();
      expect(warned, ['branding/extra.png', 'notes.txt']);
      expect(
          r.issues
              .where((i) => i.severity == ConfigSeverity.warning)
              .map((i) => i.code)
              .toSet(),
          {'bundle_file_unused'});
      expect(
          r.tree!.paths.where((p) => p.contains('extra') || p == 'notes.txt'),
          isEmpty);
    });

    test('a file name is echoed capped, and a secret-shaped one not at all',
        () {
      final token = ['gh', 'p_', 'aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789'].join();
      final long = 'branding/${'n' * 300}.png';
      final r = run(withBundle(acme, {
        '$token.png': pngBytes(10, 10),
        long: pngBytes(10, 10),
      }));
      expect(r.issues.errors, isEmpty);
      final text = r.issues.map((i) => '${i.message} ${i.field}').join('\n');
      expect(text, isNot(contains('aBcDeFgH')));
      expect(text, isNot(contains('n' * 61)));
      expect(text, contains('<redacted>'));
      for (final i in r.issues.where((i) => i.code == 'bundle_file_unused')) {
        expect(i.field!.runes.length, lessThanOrEqualTo(60));
      }
    });

    test('a clean bundle has no warning', () {
      expect(outA.issues.where((i) => i.severity == ConfigSeverity.warning),
          isEmpty);
    });
  });

  group('the slot table', () {
    test('every iOS icon of Contents.json is covered', () {
      final contents = jsonDecode(realTemplate.text(
              'ios/Runner/Assets.xcassets/AppIcon.appiconset/Contents.json')!)
          as Map<String, Object?>;
      final names = (contents['images'] as List)
          .map((e) => (e as Map)['filename'] as String)
          .toSet();
      expect(iosIconPx.keys.toSet(), names);
    });

    test('the launch image sizes follow the LaunchImage catalogue', () {
      final contents = jsonDecode(realTemplate.text(
              'ios/Runner/Assets.xcassets/LaunchImage.imageset/Contents.json')!)
          as Map<String, Object?>;
      final names = (contents['images'] as List)
          .map((e) => (e as Map)['filename'] as String)
          .toSet();
      expect(assetSlots['splash_ios']!.files.map((f) => f.relativePath).toSet(),
          names);
    });

    test('required slots are exactly the visible ones', () {
      expect(requiredAssetSlots.toSet(), {
        'app_logo',
        'app_logo_white',
        'launch_mark',
        'launcher_icon_android',
        'notification_icon_android',
        'app_icon_ios',
        'splash_android',
        'splash_ios',
      });
    });

    test('no destination is written by two slots', () {
      final seen = <String>{};
      for (final slot in assetSlots.values) {
        for (final f in slot.files) {
          for (final d in f.destinations) {
            expect(seen.add(d), isTrue, reason: d);
          }
        }
      }
    });
  });
}
