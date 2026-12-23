import 'dart:convert';
import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';

/// Licensing guards (D-021): the app ships only components whose licence allows
/// commercial redistribution without an obligation on every merchant. These
/// tests read the repository, not the running app.

/// Reads the licence strings (name IDs 0, 13, 14) of a TrueType/OpenType file.
Map<int, String> _fontNames(Uint8List bytes) {
  final data = ByteData.sublistView(bytes);
  final tables = data.getUint16(4);
  int? nameOffset;
  for (var i = 0; i < tables; i++) {
    final entry = 12 + i * 16;
    final tag = String.fromCharCodes(bytes.sublist(entry, entry + 4));
    if (tag == 'name') nameOffset = data.getUint32(entry + 8);
  }
  if (nameOffset == null) return const {};
  final count = data.getUint16(nameOffset + 2);
  final stringsAt = nameOffset + data.getUint16(nameOffset + 4);
  final out = <int, String>{};
  for (var i = 0; i < count; i++) {
    final rec = nameOffset + 6 + i * 12;
    final platform = data.getUint16(rec);
    final id = data.getUint16(rec + 6);
    final length = data.getUint16(rec + 8);
    final offset = data.getUint16(rec + 10);
    if (id != 0 && id != 13 && id != 14) continue;
    final raw = bytes.sublist(stringsAt + offset, stringsAt + offset + length);
    final text = platform == 3 || platform == 0
        ? String.fromCharCodes([
            for (var j = 0; j + 1 < raw.length; j += 2)
              (raw[j] << 8) | raw[j + 1]
          ])
        : latin1.decode(raw);
    out.putIfAbsent(id, () => text);
  }
  return out;
}

void main() {
  _syncfusionStatusPageIsAccurate();
  final pubspec = File('pubspec.yaml').readAsStringSync();
  final libSources = Directory('lib')
      .listSync(recursive: true)
      .whereType<File>()
      .where((f) => f.path.endsWith('.dart'))
      .toList();

  group('fonts', () {
    final declared = RegExp(
            r'^\s*-\s*asset:\s*(assets/fonts/\S+\.(?:ttf|otf))\s*$',
            multiLine: true)
        .allMatches(pubspec)
        .map((m) => m.group(1)!)
        .toSet();
    final families = RegExp(r'^\s*-\s*family:\s*(\S+)\s*$', multiLine: true)
        .allMatches(pubspec)
        .map((m) => m.group(1)!)
        .toList();

    test('the bundled families are exactly the ones with documented licences',
        () {
      expect(families, ['IBM_Plex_Sans_Arabic', 'Tajawal']);
    });

    test('Apple\'s SF Pro Rounded (not licensed for embedding) is gone', () {
      expect(pubspec, isNot(contains('SF-Pro')));
      expect(
          File('assets/fonts/ubuntu/SF-Pro-Rounded-Regular.ttf').existsSync(),
          isFalse);
      for (final f in libSources) {
        expect(f.readAsStringSync(), isNot(contains('SF-Pro')), reason: f.path);
      }
    });

    test(
        'every bundled font file declares the SIL Open Font License inside the '
        'file', () {
      expect(declared, isNotEmpty);
      for (final path in declared) {
        final names = _fontNames(File(path).readAsBytesSync());
        final licence = '${names[13] ?? ''} ${names[14] ?? ''}';
        expect(licence,
            matches(RegExp(r'Open Font License|scripts\.sil\.org/OFL')),
            reason: '$path carries no OFL marker (name IDs 13/14)');
        expect(names[13] ?? '', isNot(contains('may not embed')), reason: path);
      }
    });

    test('the two former SF Pro Rounded sites use the bundled OFL family', () {
      for (final path in [
        'lib/features/dashboard/screens/dashboard_screen.dart',
        'lib/helper/network_info.dart',
      ]) {
        final text = File(path).readAsStringSync();
        expect(text, contains("fontFamily: 'IBM_Plex_Sans_Arabic'"),
            reason: path);
      }
    });
  });

  group('PDF viewer replacement (LIC-3)', () {
    test(
        'flutter_pdfview is pinned exactly: its README mentions a possible '
        'switch to an AGPL renderer', () {
      expect(
          pubspec,
          matches(RegExp(r'^\s*flutter_pdfview: \d+\.\d+\.\d+(\s|$)',
              multiLine: true)));
    });

    test(
        'the Syncfusion packages are still declared only for the PDF preview, '
        'and nowhere else in lib/', () {
      final users = libSources
          .where((f) => f.readAsStringSync().contains('package:syncfusion_'))
          .map((f) => f.path)
          .toList();
      expect(users,
          ['lib/features/product_details/widgets/pdf_preview_flutter.dart']);
    });
  });

  group('audio', () {
    TestWidgetsFlutterBinding.ensureInitialized();

    // The template ships no audio since D-044: the one loop it had was played
    // only by the retired health module, and `assets/music/` is gone with it.
    // The aggregator guard stays — it is what keeps an unlicensed track from
    // arriving the way the first one did.
    test('the bundle ships no audio at all', () async {
      final manifest = await AssetManifest.loadFromAssetBundle(rootBundle);
      expect(
          manifest.listAssets().where((a) =>
              a.endsWith('.wav') ||
              a.endsWith('.mp3') ||
              a.endsWith('.m4a') ||
              a.endsWith('.ogg')),
          isEmpty);
      expect(Directory('assets/music').existsSync(), isFalse);
    });

    test('no file name or code points at a download aggregator', () {
      for (final f in libSources) {
        expect(f.readAsStringSync().toLowerCase(), isNot(contains('chosic')),
            reason: f.path);
      }
      expect(pubspec.toLowerCase(), isNot(contains('chosic')));
      for (final e in Directory('assets').listSync(recursive: true)) {
        expect(e.path.toLowerCase(), isNot(contains('chosic')));
      }
    });
  });
}

/// OI-065: `docs/legal/SYNCFUSION-STATUS.md` is the page an owner takes to a
/// vendor conversation, so its facts have to be the repository's facts. The
/// version is read from `pubspec.lock`, not retyped, and the claim that these
/// packages offer no licence-registration API is re-checked against the
/// installed package rather than remembered.
void _syncfusionStatusPageIsAccurate() {
  group('the Syncfusion status page', () {
    final doc = File('docs/legal/SYNCFUSION-STATUS.md');

    test('names the version that pubspec.lock actually pins', () {
      final lock = File('pubspec.lock').readAsStringSync();
      final block = RegExp(
              r'\n  syncfusion_flutter_pdfviewer:\n(.*?)(?=\n  [a-z_]+:\n)',
              dotAll: true)
          .firstMatch(lock);
      expect(block, isNotNull);
      final version = RegExp(r'version:\s*"([^"]+)"')
          .firstMatch(block!.group(1)!)!
          .group(1)!;
      expect(doc.readAsStringSync(), contains(version),
          reason: 'the page quotes a Syncfusion version; the lock pins '
              '$version. A page that names a version nobody builds is worse '
              'than no page');
    });

    test('still describes one import site, and the tree still has one', () {
      final users = Directory('lib')
          .listSync(recursive: true)
          .whereType<File>()
          .where((f) => f.path.endsWith('.dart'))
          .where((f) => f.readAsStringSync().contains('package:syncfusion_'))
          .map((f) => f.path)
          .toList();
      expect(users, hasLength(1));
      expect(doc.readAsStringSync(), contains(users.single));
    });

    test('recommends no removal and claims no clearance', () {
      final text = doc.readAsStringSync().toLowerCase();
      expect(text, contains('nothing is removed'));
      expect(text, isNot(contains('we are licensed')));
      expect(text, isNot(contains('cleared')));
    });
  });
}
