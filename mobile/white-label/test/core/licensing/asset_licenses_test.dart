import 'package:flutter/material.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart' show PlatformAssetBundle;
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/licensing/asset_licenses.dart';

/// Notices for what ships outside pub packages (D-021, LIC-6): the bundled
/// fonts' SIL Open Font Licence texts with their copyright lines, and the
/// statement on the first-party audio loop. Pub packages' LICENSE files are
/// collected by Flutter itself.
///
/// Every test reads the assets through its own [PlatformAssetBundle]: the
/// shared `rootBundle` caches the futures it creates, and a future created
/// inside a widget test's fake-async zone never completes for a later test
/// (the file then fails, by timeout, whenever the widget test runs first).
Future<List<LicenseEntry>> _registered() async {
  LicenseRegistry.reset();
  registerAssetLicenses(bundle: PlatformAssetBundle());
  return LicenseRegistry.licenses.toList();
}

String _textOf(LicenseEntry e) => e.paragraphs.map((p) => p.text).join('\n');

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('both bundled font families get their OFL text with the copyright line',
      () async {
    final entries = await _registered();
    final plex =
        entries.firstWhere((e) => e.packages.contains('IBM Plex Sans Arabic'));
    final tajawal = entries.firstWhere((e) => e.packages.contains('Tajawal'));

    expect(_textOf(plex), contains('SIL OPEN FONT LICENSE Version 1.1'));
    expect(_textOf(plex), contains('Copyright © 2017 IBM Corp.'));
    expect(_textOf(plex), contains('Reserved Font Name "Plex"'));
    expect(_textOf(tajawal), contains('SIL OPEN FONT LICENSE Version 1.1'));
    expect(_textOf(tajawal), contains('Copyright 2018 Boutros International'));
    // The per-file copyright strings that ship inside the font files.
    expect(_textOf(plex), contains('Copyright 2019 IBM Corp.'));
    expect(_textOf(tajawal), contains('2017 by Boutros International'));
  });

  test('nothing is claimed for assets whose licence is unproven', () async {
    final names = (await _registered()).expand((e) => e.packages).toSet();
    expect(names, {
      'IBM Plex Sans Arabic',
      'Tajawal',
      // Added for OI-047 / LIC-8: the prebuilt PDFium that every Android build
      // links in through flutter_pdfview. Its own text states what about it is
      // still unestablished, which is the subject of
      // test/core/licensing/native_pdf_notices_test.dart.
      'PDF preview native libraries (Android)',
      'Other Gradle-resolved Android dependencies',
    });
  });

  testWidgets('the notices page opens and lists the registered entries',
      (tester) async {
    LicenseRegistry.reset();
    registerAssetLicenses(bundle: PlatformAssetBundle());
    await tester.pumpWidget(MaterialApp(
      home: Builder(
        builder: (context) => TextButton(
          onPressed: () => openLicenseNotices(context,
              applicationName: 'Acme Shop', applicationVersion: '2.1.0'),
          child: const Text('open'),
        ),
      ),
    ));
    await tester.tap(find.text('open'));
    // The page reads the registry asynchronously (real I/O) while a spinner
    // animates, so pumpAndSettle can never settle; let real time pass instead.
    for (var i = 0; i < 100 && find.text('Tajawal').evaluate().isEmpty; i++) {
      await tester.runAsync(
          () => Future<void>.delayed(const Duration(milliseconds: 20)));
      await tester.pump(const Duration(milliseconds: 50));
    }

    expect(find.text('Acme Shop'), findsWidgets);
    expect(find.text('2.1.0'), findsWidgets);
    expect(find.text('IBM Plex Sans Arabic'), findsOneWidget);
    expect(find.text('Tajawal'), findsOneWidget);
  });
}
