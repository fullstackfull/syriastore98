import 'dart:io';

import 'package:flutter/painting.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/core/config/build_config_validator.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/config/launch_colors.dart';
import 'package:syriapharmacy/core/config/template_identity.dart';

void main() {
  group('parseLaunchBackground', () {
    test('#RRGGBB, with or without the #, in any case, with spaces', () {
      expect(parseLaunchBackground('#1A237E'), const Color(0xFF1A237E));
      expect(parseLaunchBackground('1a237e'), const Color(0xFF1A237E));
      expect(parseLaunchBackground('  #0b3d2e '), const Color(0xFF0B3D2E));
      expect(parseLaunchBackground('#FFFFFF'), const Color(0xFFFFFFFF));
      expect(parseLaunchBackground('#000000'), const Color(0xFF000000));
    });

    test('any bad value is the template colour, and nothing throws', () {
      for (final bad in <String?>[
        null,
        '',
        '   ',
        '#',
        '#12345',
        '#1234567',
        '#1A237E80',
        '#GGGGGG',
        'red',
        '0x1A237E',
        '#1A237E;',
        '#1A 237E',
      ]) {
        expect(parseLaunchBackground(bad), LaunchColors.templateBackground,
            reason: '"$bad"');
      }
    });
  });

  group('the template default', () {
    test('LAUNCH_BACKGROUND defaults to the template colour', () {
      expect(BuildDefines.launchBackground, TemplateIdentity.launchBackground);
      expect(AppBuildConfig.current.launchBackground, '#1A237E');
      expect(LaunchColors.background, const Color(0xFF1A237E));
    });

    test('it is the colour the native launch screen already uses', () {
      final xml =
          File('android/app/src/main/res/values/colors.xml').readAsStringSync();
      final native =
          RegExp(r'<color name="launch_background">#([0-9A-Fa-f]{8})</color>')
              .firstMatch(xml)!
              .group(1)!;
      expect(native.toUpperCase(), 'FF1A237E');
      expect(
          LaunchColors.templateBackground, Color(int.parse(native, radix: 16)));
    });
  });

  group('the cover gradient', () {
    test('is derived from the background, dark end equal to it', () {
      const base = Color(0xFF0B3D2E);
      final cover = LaunchColors.coverFor(base);
      expect(cover, hasLength(3));
      expect(cover.last, base);
      expect(cover.first.computeLuminance(),
          greaterThan(cover[1].computeLuminance()));
      expect(cover[1].computeLuminance(), greaterThan(base.computeLuminance()));
    });
  });

  group('the define in the build validator', () {
    test('is a known key and accepted when it is a colour', () {
      expect(buildDefineKeys, contains('LAUNCH_BACKGROUND'));
      final r = validateBuildDefines(<String, Object?>{
        'LAUNCH_BACKGROUND': '#0B3D2E',
      });
      expect(r.issues.where((i) => i.code == 'unknown_define'), isEmpty);
      expect(r.issues.where((i) => i.code == 'launch_background_invalid'),
          isEmpty);
      expect(r.config.launchBackground, '#0B3D2E');
    });

    test('a bad colour is a warning, and an error in a release', () {
      final dev = validateBuildDefines(<String, Object?>{
        'LAUNCH_BACKGROUND': 'purple',
      });
      expect(dev.issues.warnings.map((i) => i.code),
          contains('launch_background_invalid'));
      expect(dev.issues.errors.map((i) => i.code),
          isNot(contains('launch_background_invalid')));

      final release = validateBuildDefines(<String, Object?>{
        'APP_ENV': 'production',
        'LAUNCH_BACKGROUND': '#12345',
      }, release: true);
      expect(release.issues.errors.map((i) => i.code),
          contains('launch_background_invalid'));
    });
  });
}
