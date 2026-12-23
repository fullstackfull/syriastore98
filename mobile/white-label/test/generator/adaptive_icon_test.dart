import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';

import '../../tool/merchant_generator/file_tree.dart';
import '../../tool/merchant_generator/generator.dart';
import '../../tool/merchant_generator/transforms.dart';
import 'real_template.dart';
import 'synthetic_merchants.dart';

/// P3-6: a merchant's own **adaptive** launcher icon.
///
/// Android 8.0 masks a legacy launcher bitmap into whatever shape the launcher
/// wants, so an app without an adaptive icon looks shrunken or badly cropped on
/// every device since 2017 — and `minSdk` here is 24, so that is nearly every
/// device. The merchant therefore supplies a transparent **foreground** at the
/// adaptive sizes and a background colour, and the generator writes both.
///
/// The rule that shapes every test below: **template artwork must never reach a
/// merchant's launcher.** A merchant that supplies no adaptive layers has the
/// adaptive icon *removed* from its export, so Android falls back to that
/// merchant's own legacy bitmaps — never to the template's neutral mark.
const String _res = 'android/app/src/main/res';
const String _anydpi = '$_res/mipmap-anydpi-v26';
const Map<String, int> _foregroundPx = {
  'mdpi': 108,
  'hdpi': 162,
  'xhdpi': 216,
  'xxhdpi': 324,
  'xxxhdpi': 432,
};

String _text(FileTree tree, String path) =>
    utf8.decode(tree.bytes(path) ?? const <int>[]);

/// The IHDR width and height of a PNG, so a test can prove the generator wrote
/// the size the slot promises rather than a scaled copy.
(int, int) _pngSize(List<int> bytes) {
  final w =
      (bytes[16] << 24) | (bytes[17] << 16) | (bytes[18] << 8) | bytes[19];
  final h =
      (bytes[20] << 24) | (bytes[21] << 16) | (bytes[22] << 8) | bytes[23];
  return (w, h);
}

/// Whether the PNG declares an alpha channel (colour type 4 or 6).
bool _hasAlpha(List<int> bytes) => bytes[25] == 4 || bytes[25] == 6;

/// A manifest with the adaptive slot taken out: a merchant that did not supply
/// adaptive layers.
Map<String, Object?> _withoutAdaptive(SyntheticMerchant m) {
  final manifest = m.manifestCopy();
  final branding = manifest['branding']! as Map<String, Object?>;
  (branding['assets']! as Map<String, Object?>).remove('adaptive_icon_android');
  branding.remove('adaptive_icon_background');
  return manifest;
}

void main() {
  group('the template itself', () {
    test('carries an adaptive launcher icon that resolves', () {
      final xml = _text(realTemplate, '$_anydpi/ic_launcher.xml');
      expect(xml, isNotEmpty,
          reason: 'without mipmap-anydpi-v26/ic_launcher.xml every launcher '
              'since Android 8 masks the legacy bitmap');
      expect(xml, contains('<adaptive-icon'));
      expect(xml, contains('@mipmap/ic_launcher_foreground'));
      expect(xml, contains('@color/ic_launcher_background'));

      // The round variant must exist too: a launcher that asks for
      // android:roundIcon and finds nothing falls back to the legacy bitmap.
      expect(_text(realTemplate, '$_anydpi/ic_launcher_round.xml'),
          contains('<adaptive-icon'));

      // Every reference resolves inside the template, or the build fails.
      expect(_text(realTemplate, '$_res/values/colors.xml'),
          contains('name="ic_launcher_background"'));
      for (final bucket in _foregroundPx.keys) {
        final path = '$_res/mipmap-$bucket/ic_launcher_foreground.png';
        final bytes = realTemplate.bytes(path);
        expect(bytes, isNotNull, reason: 'missing $path');
        expect(
            _pngSize(bytes!), (_foregroundPx[bucket]!, _foregroundPx[bucket]!),
            reason: '$path must be the adaptive 108dp canvas at this density');
        expect(_hasAlpha(bytes), isTrue,
            reason: 'an adaptive foreground is transparent outside the mark; '
                '$path has no alpha channel');
      }
    });

    test('names no resource the anydpi files cannot find', () {
      final references = <String>{};
      for (final file in ['ic_launcher.xml', 'ic_launcher_round.xml']) {
        for (final m in RegExp(r'@(mipmap|drawable|color)/(\w+)')
            .allMatches(_text(realTemplate, '$_anydpi/$file'))) {
          references.add('${m.group(1)}/${m.group(2)}');
        }
      }
      expect(references, isNotEmpty);
      final colors = _text(realTemplate, '$_res/values/colors.xml');
      for (final reference in references) {
        final parts = reference.split('/');
        if (parts.first == 'color') {
          expect(colors, contains('name="${parts.last}"'),
              reason: 'colors.xml declares no ${parts.last}');
          continue;
        }
        final found = _foregroundPx.keys.any((bucket) =>
                realTemplate.bytes('$_res/mipmap-$bucket/${parts.last}.png') !=
                null) ||
            realTemplate.bytes('$_res/${parts.first}/${parts.last}.xml') !=
                null;
        expect(found, isTrue, reason: 'nothing provides $reference');
      }
    });
  });

  group('a merchant that supplies adaptive layers', () {
    test('gets its own foreground at every density, never the template\'s', () {
      final acme = acmeMerchant();
      final result = generateReal(acme);
      expect(result.issues.errors, isEmpty);
      final tree = result.tree!;

      for (final bucket in _foregroundPx.keys) {
        final path = '$_res/mipmap-$bucket/ic_launcher_foreground.png';
        final written = tree.bytes(path);
        expect(written, isNotNull, reason: 'missing $path in the export');
        expect(
            written,
            acme.bundle[
                'branding/adaptive/mipmap-$bucket/ic_launcher_foreground.png'],
            reason: '$path must be the merchant\'s own bytes');
        expect(written, isNot(realTemplate.bytes(path)),
            reason: 'the template\'s neutral mark reached a merchant launcher');
        expect(_pngSize(written!),
            (_foregroundPx[bucket]!, _foregroundPx[bucket]!));
      }
    });

    test('gets its own adaptive background colour', () {
      final acme = acmeMerchant();
      final manifest = acme.manifestCopy();
      final branding = manifest['branding']! as Map<String, Object?>;
      branding['adaptive_icon_background'] = '#2D7D46';
      final result = generateReal(acme, manifest: manifest);
      expect(result.issues.errors, isEmpty);
      expect(_text(result.tree!, '$_res/values/colors.xml'),
          contains('<color name="ic_launcher_background">#FF2D7D46</color>'));
    });

    test('falls back to its launch background when it names no icon background',
        () {
      final acme = acmeMerchant();
      final manifest = acme.manifestCopy();
      final branding = manifest['branding']! as Map<String, Object?>;
      branding.remove('adaptive_icon_background');
      final launch = branding['launch_background'] as String?;
      expect(launch, isNotNull,
          reason: 'this merchant fixture is expected to set launch_background');
      final result = generateReal(acme, manifest: manifest);
      expect(result.issues.errors, isEmpty);
      final colors = _text(result.tree!, '$_res/values/colors.xml');
      expect(colors, contains('<color name="ic_launcher_background">'));
      // The same colour the splash uses: one brand surface, not an invented one.
      final icon = RegExp(r'<color name="ic_launcher_background">([^<]+)<')
          .firstMatch(colors)!
          .group(1)!;
      final splash = RegExp(r'<color name="launch_background">([^<]+)<')
          .firstMatch(colors)!
          .group(1)!;
      expect(icon, splash);
    });

    test('keeps the adaptive XML files', () {
      final result = generateReal(acmeMerchant());
      expect(result.issues.errors, isEmpty);
      expect(result.tree!.bytes('$_anydpi/ic_launcher.xml'), isNotNull);
      expect(result.tree!.bytes('$_anydpi/ic_launcher_round.xml'), isNotNull);
      expect(result.removedFiles, isNot(contains('$_anydpi/ic_launcher.xml')));
    });
  });

  group('a merchant that supplies no adaptive layers', () {
    test('has the adaptive icon removed rather than inheriting template art',
        () {
      final bravo = bravoMerchant();
      final result = generateReal(bravo, manifest: _withoutAdaptive(bravo));
      expect(result.issues.errors, isEmpty);
      final tree = result.tree!;

      expect(tree.bytes('$_anydpi/ic_launcher.xml'), isNull,
          reason: 'the adaptive icon would have drawn the template\'s mark');
      expect(tree.bytes('$_anydpi/ic_launcher_round.xml'), isNull);
      expect(result.removedFiles, contains('$_anydpi/ic_launcher.xml'));
      expect(result.removedFiles, contains('$_anydpi/ic_launcher_round.xml'));

      // No foreground bitmap is left behind either.
      for (final bucket in _foregroundPx.keys) {
        expect(tree.bytes('$_res/mipmap-$bucket/ic_launcher_foreground.png'),
            isNull,
            reason: 'an unused template foreground stayed in the export');
      }

      // And the legacy bitmaps Android will now use are the merchant's own.
      for (final bucket in const ['mdpi', 'xxxhdpi']) {
        final path = '$_res/mipmap-$bucket/ic_launcher.png';
        expect(tree.bytes(path), isNot(realTemplate.bytes(path)),
            reason: '$path is still the template\'s art');
      }
    });

    test('leaves no launcher reference the merchant\'s build cannot resolve',
        () {
      // The defect this pins, found by actually building merchant B: the
      // template's manifest declares `android:roundIcon="@mipmap/
      // ic_launcher_round"`, and `ic_launcher_round` exists ONLY as the
      // adaptive XML — there is no round legacy bitmap at any density. So
      // removing the adaptive icon left the manifest pointing at nothing and
      // aapt2 refused the whole build:
      //   "error: resource mipmap/ic_launcher_round (aka
      //    com.bravo.mart:mipmap/ic_launcher_round) not found".
      // Every merchant that supplies no adaptive layers got an export that
      // could not be built, and only a real build of the SECOND merchant could
      // show it.
      final bravo = bravoMerchant();
      final result = generateReal(bravo, manifest: _withoutAdaptive(bravo));
      final tree = result.tree!;
      final manifest = _text(tree, 'android/app/src/main/AndroidManifest.xml');

      // What resources the export actually provides, by kind and name.
      final provided = <String>{};
      for (final path in tree.paths) {
        final m =
            RegExp(r'/res/(mipmap|drawable)[^/]*/([^/.]+)\.').firstMatch(path);
        if (m != null) provided.add('${m.group(1)}/${m.group(2)}');
      }
      expect(provided, isNotEmpty,
          reason: 'the scan found no resources at all');

      for (final m
          in RegExp(r'@(mipmap|drawable)/(\w+)').allMatches(manifest)) {
        expect(provided, contains('${m.group(1)}/${m.group(2)}'),
            reason: 'the manifest names @${m.group(1)}/${m.group(2)} and '
                'nothing in this export provides it: aapt2 fails the build');
      }
    });
  });

  test('the template mark reaches neither merchant', () {
    // There is no A-versus-B comparison of foregrounds here on purpose:
    // merchant B supplies no adaptive layers, which is the other half of this
    // feature and is asserted above. What must hold for both is that the
    // template's own neutral mark never ends up in a merchant's launcher.
    final a = generateReal(acmeMerchant());
    final bravo = bravoMerchant();
    final b = generateReal(bravo, manifest: _withoutAdaptive(bravo));
    var compared = 0;
    for (final bucket in _foregroundPx.keys) {
      final path = '$_res/mipmap-$bucket/ic_launcher_foreground.png';
      final template = realTemplate.bytes(path);
      expect(template, isNotNull, reason: 'the template lost $path');
      expect(a.tree!.bytes(path), isNot(template),
          reason: 'merchant A would show the template mark at $bucket');
      expect(b.tree!.bytes(path), isNull,
          reason: 'merchant B kept a template foreground at $bucket');
      compared++;
    }
    expect(compared, _foregroundPx.length,
        reason: 'every density must be checked, not skipped');
  });

  /// Session 11, Task D. The keep/remove decision was keyed on the background
  /// COLOUR, not on the adaptive asset slot, and nothing couples the two
  /// fields — the slot is optional on purpose. So the two could disagree, in
  /// both directions, and a merchant export carried the consequence.
  group('the colour and the artwork can disagree, and must not decide alone',
      () {
    /// A merchant that set `branding.adaptive_icon_background` and supplied no
    /// adaptive foreground. A platform form that offers the colour picker
    /// before the artwork upload produces exactly this.
    Map<String, Object?> colourButNoSlot(SyntheticMerchant m) {
      final manifest = m.manifestCopy();
      final branding = manifest['branding']! as Map<String, Object?>;
      (branding['assets']! as Map<String, Object?>)
          .remove('adaptive_icon_android');
      branding['adaptive_icon_background'] = '#123456';
      return manifest;
    }

    test('a colour with no foreground must not keep the template mark', () {
      final acme = acmeMerchant();
      final r = generateReal(acme, manifest: colourButNoSlot(acme));
      expect(r.tree, isNotNull, reason: r.issues.join('\n'));

      for (final bucket in _foregroundPx.keys) {
        final path = '$_res/mipmap-$bucket/ic_launcher_foreground.png';
        expect(r.tree!.bytes(path), isNull,
            reason: 'this merchant supplied no adaptive foreground, so the '
                'file that stays at $path is the template\'s own neutral '
                'mark — drawn on every launcher since Android 8 (D-035)');
      }
      expect(r.tree!.bytes('$_anydpi/ic_launcher.xml'), isNull,
          reason: 'and the adaptive XML that points at it must go too');
      expect(r.tree!.bytes('$_anydpi/ic_launcher_round.xml'), isNull);
    });

    test('a colour with no foreground is reported, not silently ignored', () {
      final acme = acmeMerchant();
      final r = generateReal(acme, manifest: colourButNoSlot(acme));
      final codes = r.issues.map((i) => i.code).join(' ');
      expect(codes, contains('adaptive_icon'),
          reason: 'the operator set a colour that now reaches nothing; that '
              'is worth one warning rather than silence');
    });

    /// A merchant that supplied adaptive layers and set no colour anywhere —
    /// neither `adaptive_icon_background` nor `launch_background`.
    Map<String, Object?> slotButNoColour(SyntheticMerchant m) {
      final manifest = m.manifestCopy();
      final branding = manifest['branding']! as Map<String, Object?>;
      branding.remove('adaptive_icon_background');
      branding.remove('launch_background');
      return manifest;
    }

    test('a foreground with no colour is refused, not half-written', () {
      final acme = acmeMerchant();
      final r = generateReal(acme, manifest: slotButNoColour(acme));

      // Either the run is refused with a coded issue, or it produces a
      // coherent adaptive icon. What must not happen is the third outcome the
      // old code produced: the adaptive XMLs deleted, the merchant's own five
      // foregrounds written back by the later asset transform, and
      // android:roundIcon dropped — five orphan PNGs and a merchant's
      // uploaded artwork silently discarded.
      if (r.tree == null) {
        expect(r.issues.errors.map((i) => i.code).join(' '),
            contains('adaptive_icon'));
        return;
      }
      final xml = _text(r.tree!, '$_anydpi/ic_launcher.xml');
      final hasForeground = _foregroundPx.keys.any((b) =>
          r.tree!.bytes('$_res/mipmap-$b/ic_launcher_foreground.png') != null);
      expect(hasForeground, xml.isNotEmpty,
          reason: 'foregrounds without the XML that references them are '
              'orphans, and the XML without them does not resolve');
    });
  });

  test('an opaque foreground is refused, not silently masked', () {
    final acme = acmeMerchant();
    final bundle = acme.bundleCopy();
    // A fully opaque PNG of the right size: legal as a legacy icon, wrong as an
    // adaptive foreground, because the launcher would show a filled square.
    bundle['branding/adaptive/mipmap-mdpi/ic_launcher_foreground.png'] =
        pngBytes(108, 108, alpha: false, seed: 7);
    final result = generateMerchantSource(
      template: realTemplate,
      descriptor: realDescriptor,
      manifestJson: acme.manifestCopy(),
      bundle: bundle,
      transforms: allTransforms,
    );
    expect(result.issues.errors, isNotEmpty,
        reason: 'the alpha rule of the slot must refuse an opaque foreground');
    expect(result.issues.errors.map((i) => i.code).join(' '), contains('asset'),
        reason: 'the issue should name the asset rule, not something else');
  });
}
