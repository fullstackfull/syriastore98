import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart' show PlatformAssetBundle;
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/licensing/asset_licenses.dart';

/// OI-047 / LIC-8: the notices of the native libraries that every **Android**
/// build already links in.
///
/// `flutter_pdfview` is a direct dependency, so its Gradle side pulls
/// `com.github.marain87:AndroidPdfViewer` and `:PdfiumAndroid`, and the latter
/// ships eight prebuilt objects — a PDFium build with third-party code statically
/// linked into it. Flutter's licence page collects the LICENSE files of *pub*
/// packages and of the engine; it cannot see a Gradle artifact, so none of those
/// notices reached the app, while BSD-3-Clause (PDFium), the FreeType licence and
/// OpenJPEG's BSD-2 all oblige a *binary* redistributor to reproduce them.
///
/// What this test pins is the honesty of the entry as much as its presence: the
/// shipped AARs carry no notice file and the PDFium revision in them is
/// undocumented, so the entry must say that the set is what could be identified,
/// not that the chain is cleared.
Future<List<LicenseEntry>> _registered() async {
  LicenseRegistry.reset();
  registerAssetLicenses(bundle: PlatformAssetBundle());
  return LicenseRegistry.licenses.toList();
}

String _textOf(LicenseEntry e) => e.paragraphs.map((p) => p.text).join('\n');

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  Future<String> pdfEntry() async {
    final entries = await _registered();
    final entry = entries.firstWhere(
        (e) => e.packages.any((p) => p.contains('PDF')),
        orElse: () => throw StateError(
            'no notice is registered for the native PDF libraries, which '
            'every Android build links in (OI-047)'));
    return _textOf(entry);
  }

  test('the artifacts the build actually resolves are named, with hashes',
      () async {
    final text = await pdfEntry();
    // Naming the coordinate is not enough: JitPack serves a coordinate, not a
    // fixed artifact, so the notice records what was measured.
    expect(text, contains('com.github.marain87:AndroidPdfViewer:3.2.8'));
    expect(text, contains('com.github.marain87:PdfiumAndroid:1.9.8'));
    expect(
        text,
        contains(
            'b9c7aaaf46119c47fdef2660d5f384f5f3443a8569f84f1917d885447b476833'));
    expect(
        text,
        contains(
            '8897d2ad45d59b233a44c5493f8c1055f3c843839d86e3e73aa7c8e3fc3371c2'));
  });

  test('PDFium\'s own notice is reproduced, as binary redistribution requires',
      () async {
    final text = await pdfEntry();
    expect(text, contains('Copyright 2014 The PDFium Authors'));
    expect(text, contains('Redistributions in binary form must reproduce'));
  });

  test('every component identified inside the binary carries its notice',
      () async {
    final text = await pdfEntry();
    // FreeType's licence obliges a binary redistributor to credit the team in
    // so many words; that sentence is the obligation, so it is asserted
    // verbatim rather than by licence name.
    expect(text, contains('based in part of the work of the FreeType Team'));
    // OpenJPEG: BSD-2-Clause, as published with the project.
    expect(text, contains('2-clauses'));
    expect(text, contains('OpenJPEG'));
    // The statically linked LLVM libc++ is Apache-2.0 with the LLVM exception,
    // which is a different licence from plain Apache-2.0.
    expect(text, contains('LLVM Exception'));
    // abseil-cpp is Apache-2.0; the Apache text travels with the PDFium file.
    expect(text, contains('abseil'));
    expect(text, contains('Apache License'));
    // The literal copyright string that is inside the shipped object.
    expect(text, contains('Adobe Systems Incorporated'));
  });

  test('the entry does not read as a completed clearance', () async {
    final text = await pdfEntry();
    final lower = text.toLowerCase();
    // The two facts that stop this being a clearance: no notice file inside
    // the AARs, and no way to know which PDFium revision is in the object.
    expect(lower, contains('undocumented'));
    expect(lower, contains('stripped'));
    expect(text, contains('OI-047'));
    // And the honest limit: a stripped binary cannot be proven to contain only
    // what was identified in it.
    expect(lower, anyOf(contains('may be incomplete'), contains('incomplete')));
  });

  test('the notice applies to Android builds and says so', () async {
    final text = await pdfEntry();
    expect(text, contains('Android'));
    // iOS uses PDFKit, which is the platform's own; nothing is redistributed
    // there, and the entry must not imply otherwise.
    expect(text, contains('PDFKit'));
  });
}
