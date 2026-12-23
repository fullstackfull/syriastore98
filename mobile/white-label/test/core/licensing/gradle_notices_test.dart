import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart' show PlatformAssetBundle;
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/licensing/asset_licenses.dart';

/// OI-064: the Gradle side of an Android build pulls more than the PDF chain
/// that `native_pdf_notices_test.dart` already covers, and Flutter's licence
/// page cannot see any of it — it collects the LICENSE files of *pub* packages
/// and of the engine.
///
/// Three artifacts were audited from the module cache of a real build:
///
/// * `org.apache.tika:tika-core:3.2.3` (through `file_picker`) is Apache-2.0
///   **and carries a `META-INF/NOTICE`**, which §4(d) of that licence obliges a
///   redistributor to reproduce. The text is 171 bytes and is quoted verbatim;
///   nothing about it is paraphrased or invented.
/// * `eu.simonbinder:sqlite3-native-library:3.52.0` (through
///   `sqlite3_flutter_libs`) ships three prebuilt `libsqlite3.so` and declares
///   **Public Domain** in its POM, pointing at sqlite.org's copyright page.
/// * `androidx.datastore:datastore-core-android` ships four small
///   `libdatastore_shared_counter.so` and declares Apache-2.0.
///
/// The test holds the entry to naming them with the evidence, and to saying
/// what is *not* established — the audit is of one resolution on one machine,
/// and the iOS/CocoaPods side is not covered at all.
Future<List<LicenseEntry>> _registered() async {
  LicenseRegistry.reset();
  registerAssetLicenses(bundle: PlatformAssetBundle());
  return LicenseRegistry.licenses.toList();
}

String _textOf(LicenseEntry e) => e.paragraphs.map((p) => p.text).join('\n');

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  Future<String> gradleEntry() async {
    final entries = await _registered();
    final entry = entries.firstWhere(
      (e) => e.packages.any((p) => p.contains('Gradle')),
      orElse: () => throw StateError(
          'no notice is registered for the other Gradle-resolved artifacts '
          '(OI-064): Apache Tika carries a NOTICE that a redistributor must '
          'reproduce, and two more artifacts ship prebuilt native libraries'),
    );
    return _textOf(entry);
  }

  test('Apache Tika\'s NOTICE is reproduced word for word', () async {
    final text = await gradleEntry();
    // The exact file, from META-INF/NOTICE of tika-core-3.2.3.jar.
    expect(text, contains('Apache Tika core'));
    expect(
        text, contains('Copyright 2007-2025 The Apache Software Foundation'));
    // The words are verbatim; `LicenseEntryWithLineBreaks` is what decides
    // where a paragraph breaks when the page renders, so the assertion is on
    // the sentence rather than on the file's own line wrapping.
    expect(text, contains('This product includes software developed at'));
    expect(text,
        contains('The Apache Software Foundation (http://www.apache.org/).'));
    expect(text, contains('tika-core:3.2.3'));
    expect(text, contains('file_picker'),
        reason: 'a reader has to know why a document-parsing library is in a '
            'shop application at all');
  });

  test('the two artifacts that ship .so files are named with their evidence',
      () async {
    final text = await gradleEntry();

    expect(text, contains('sqlite3-native-library:3.52.0'));
    expect(text, contains('Public Domain'),
        reason: 'that is what its POM declares, and it is why it needs no '
            'notice of its own');
    expect(text, contains('libsqlite3.so'));
    expect(text, contains('armeabi-v7a'));

    expect(text, contains('datastore-core-android'));
    expect(text, contains('libdatastore_shared_counter.so'));
  });

  test('digests are given, because a coordinate is not an artifact', () async {
    final text = await gradleEntry();
    // The AAR this application was measured against.
    expect(text, contains('2,395,890 bytes'));
    expect(RegExp(r'sha256 [0-9a-f]{64}').allMatches(text).length,
        greaterThanOrEqualTo(2),
        reason: 'each audited artifact is identified by its digest, like the '
            'PDF chain before it');
  });

  test('the entry states the limits of the audit instead of implying none',
      () async {
    final text = await gradleEntry();
    for (final phrase in const [
      'one resolution',
      'CocoaPods',
    ]) {
      expect(text, contains(phrase),
          reason: 'the scope of this audit has to travel with it: it is the '
              'Android/Gradle side as resolved once, and the Apple side is '
              'not covered');
    }
    expect(text.toLowerCase(), isNot(contains('fully licensed')));
    expect(text.toLowerCase(), isNot(contains('cleared')));
  });

  test('it does not duplicate the PDF entry', () async {
    final entries = await _registered();
    final gradle =
        entries.where((e) => e.packages.any((p) => p.contains('Gradle')));
    final pdf = entries.where((e) => e.packages.any((p) => p.contains('PDF')));
    expect(gradle.length, 1);
    expect(pdf.length, 1, reason: 'the PDFium chain keeps its own entry');
  });
}
