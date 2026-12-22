import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

/// Licence notices for what ships outside pub packages (D-021, LIC-6).
///
/// Flutter collects the LICENSE files of every pub package and of the engine
/// into the in-app licence page by itself. This adds what it cannot see: the
/// bundled fonts (SIL Open Font License 1.1, which requires the copyright
/// notice and the licence text to travel with the fonts), the statement that
/// the ambient audio loop is first-party, and the notices of the prebuilt
/// native PDF libraries that an Android build resolves from Gradle rather than
/// from pub (OI-047 / LIC-8). Nothing is claimed for assets whose licence is
/// unproven; those are listed as open items in docs/legal/ASSET-PROVENANCE.md
/// instead, and the PDF entry says in its own text what about it is still
/// unestablished.
///
/// Call once at start-up, before the licence page is opened.
void registerAssetLicenses({AssetBundle? bundle}) {
  final assets = bundle ?? rootBundle;
  LicenseRegistry.addLicense(() async* {
    final plex =
        await assets.loadString('assets/licenses/ibm-plex-sans-arabic-OFL.txt');
    yield LicenseEntryWithLineBreaks(
      const ['IBM Plex Sans Arabic'],
      'Bundled files: assets/fonts/IBM_Plex_Sans_Arabic/*.ttf\n'
      'Copyright notice carried by the font files: '
      'Copyright 2019 IBM Corp. All rights reserved.\n'
      'Licence, as published with the font family:\n\n$plex',
    );

    final tajawal = await assets.loadString('assets/licenses/tajawal-OFL.txt');
    yield LicenseEntryWithLineBreaks(
      const ['Tajawal'],
      'Bundled files: assets/fonts/Tajawal/*.ttf\n'
      'Copyright notice carried by the font files: '
      '(c) 2017 by Boutros International. All rights reserved.\n'
      'Licence, as published with the font family:\n\n$tajawal',
    );

    // OI-047 / LIC-8. Flutter's registry collects pub packages and the engine;
    // a Gradle artifact is invisible to it, so the prebuilt PDFium that every
    // Android build links in through `flutter_pdfview` arrived with no notice
    // at all, while BSD-3-Clause, the FreeType licence and OpenJPEG's BSD-2 all
    // oblige a *binary* redistributor to reproduce theirs.
    final pdfium =
        await assets.loadString('assets/licenses/pdfium-LICENSE.txt');
    final freetype =
        await assets.loadString('assets/licenses/freetype-FTL.txt');
    final openjpeg =
        await assets.loadString('assets/licenses/openjpeg-LICENSE.txt');
    final libcxx =
        await assets.loadString('assets/licenses/llvm-libcxx-LICENSE.txt');
    yield LicenseEntryWithLineBreaks(
      const ['Other Gradle-resolved Android dependencies'],
      'Notices for artifacts that an Android build resolves through Gradle '
      'rather than through pub, other than the PDF chain above (OI-064).\n\n'
      'Apache Tika core 3.2.3 (org.apache.tika:tika-core:3.2.3), pulled in by '
      'the file_picker package, which uses it to detect the type of a file a '
      'customer selects. JAR, 778,543 bytes, sha256 4b697ae09a76b50102750816e9bd3ad26d89161ba65ddabdeee7ef3830428fd1. Licensed '
      'under the Apache License 2.0, and the JAR carries a META-INF/NOTICE, '
      'which section 4(d) of that licence obliges a redistributor to '
      'reproduce. It is reproduced here exactly as published:\n\n'
      'Apache Tika core\n'
      'Copyright 2007-2025 The Apache Software Foundation\n\n'
      'This product includes software developed at\n'
      'The Apache Software Foundation (http://www.apache.org/).\n\n'
      'Its own META-INF/DEPENDENCIES names SLF4J API 2.0.17 (MIT) and Apache '
      'Commons IO 2.20.0 (Apache 2.0); whether a given build resolves them is '
      'a property of that build.\n\n'
      'sqlite3-native-library 3.52.0 '
      '(eu.simonbinder:sqlite3-native-library:3.52.0), pulled in by the '
      'sqlite3_flutter_libs package. AAR, 2,395,890 bytes, sha256 '
      'ff67b2bad158b93f660616d6cc1f8a73bfc6cb1e10dfdd9e682a05122571cb58. Its POM declares the licence as Public Domain, pointing at '
      'https://www.sqlite.org/copyright.html, which is why it carries no '
      'notice file of its own. It ships three prebuilt libsqlite3.so, for '
      'arm64-v8a (1,526,536 bytes), armeabi-v7a (1,524,844) and x86_64 '
      '(1,550,040).\n\n'
      'androidx.datastore:datastore-core-android, a transitive dependency of '
      'the preferences storage. AAR, 210,313 bytes, sha256 435edad7bcb1fbb1a2a46de7be4d6daf299479b3328ebf757ebdfe02810cbdd8. Its POM '
      'declares the Apache License 2.0, whose text travels with the other '
      'Apache-licensed entries in this page. It ships four small '
      'libdatastore_shared_counter.so (arm64-v8a, armeabi-v7a, x86, x86_64).\n\n'
      'What this entry does not establish. It is the result of auditing one '
      'resolution on one build machine: a Gradle coordinate is not an '
      'artifact, which is why each one above is identified by its digest. The '
      'iOS side is not covered at all — CocoaPods dependencies are resolved on '
      'a macOS machine this project has never had — and the Facebook SDK, '
      'whose own terms are not an open-source licence, is recorded in '
      'docs/legal/NATIVE-DEPENDENCIES.md rather than here.',
    );

    yield LicenseEntryWithLineBreaks(
      const ['PDF preview native libraries (Android)'],
      'Notice for the native libraries that Android builds of this application '
      'link in (OI-047 / LIC-8).\n\n'
      'PDF preview on Android is drawn through the flutter_pdfview package, '
      'whose Gradle side resolves two artifacts from JitPack. A JitPack '
      'coordinate is not pinned to a checksum, so these are the artifacts this '
      'application was built against, with the sizes and digests measured from '
      'them:\n\n'
      '  com.github.marain87:AndroidPdfViewer:3.2.8\n'
      '    AAR, 74,356 bytes, sha256 '
      'b9c7aaaf46119c47fdef2660d5f384f5f3443a8569f84f1917d885447b476833\n'
      '    Licence declared in its POM: Apache License 2.0. The AAR itself '
      'carries no licence or notice file.\n'
      '  com.github.marain87:PdfiumAndroid:1.9.8\n'
      '    AAR, 9,676,733 bytes, sha256 '
      '8897d2ad45d59b233a44c5493f8c1055f3c843839d86e3e73aa7c8e3fc3371c2\n'
      '    Licence declared in its POM: "Other", with an empty URL. The AAR '
      'carries no licence or notice file, and ships prebuilt '
      'libpdfium.cr.so and libpdfiumandroid.so for arm64-v8a, armeabi-v7a, '
      'x86 and x86_64.\n\n'
      'The second artifact is a PDFium build with third-party code statically '
      'linked into it. Those objects are stripped and the PDFium revision in '
      'them is undocumented, so the components listed below are the ones that '
      'could be identified from exported symbols and embedded strings: the set '
      'may be incomplete, and nothing here is a cleared licence chain.\n\n'
      'Identified, with the notice each one requires:\n'
      '  PDFium - BSD-3-Clause; the text below is the licence file published '
      'by the PDFium project, which also carries the Apache License 2.0 that '
      'the project applies to contributions.\n'
      '  FreeType - the FreeType Project licence (text below). Its clause 2 '
      'obliges a binary redistributor to state the following, so it is stated '
      'here: this software is based in part of the work of the FreeType Team '
      '(https://www.freetype.org).\n'
      '  OpenJPEG - BSD-2-Clause (text below).\n'
      '  abseil-cpp - Apache License 2.0; that text travels with the PDFium '
      'licence file below.\n'
      '  LLVM libc++ - Apache License 2.0 with LLVM Exceptions (text below).\n'
      '  Adobe CMap / base-font data - the shipped object carries the literal '
      'notice "Copyright (c) 1990-1994 Adobe Systems Incorporated". Which '
      'Adobe resource it belongs to, and so its exact terms, could not be '
      'determined from a stripped binary.\n\n'
      'iOS builds contain none of this: flutter_pdfview draws with PDFKit, the '
      'platform framework, so nothing is redistributed there.\n\n'
      '--- PDFium, as published by the PDFium project ---\n\n$pdfium\n\n'
      '--- The FreeType Project licence ---\n\n$freetype\n\n'
      '--- OpenJPEG ---\n\n$openjpeg\n\n'
      '--- LLVM libc++ ---\n\n$libcxx',
    );
  });
}

/// Opens Flutter's licence page (pub packages, engine, and the entries added by
/// [registerAssetLicenses]).
void openLicenseNotices(
  BuildContext context, {
  required String applicationName,
  required String applicationVersion,
}) {
  showLicensePage(
    context: context,
    applicationName: applicationName,
    applicationVersion: applicationVersion,
  );
}
