import 'dart:async';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:pdfx/pdfx.dart' hide PdfViewBuilder;
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/config/build_config_validator.dart';
import 'package:syriapharmacy/features/product_details/widgets/native_pdf_preview.dart';
import 'package:syriapharmacy/features/product_details/widgets/pdf_preview_flutter.dart';
import 'package:syriapharmacy/features/product_details/widgets/platform_pdf_preview.dart';

/// LIC-3 / OI-047, Session 8: a third preview engine that renders with the
/// **platform** — `android.graphics.pdf.PdfRenderer` on Android,
/// `CGPDFDocument`/`CGPDFPage` on Apple — through `pdfx`, which ships no native
/// binary of its own. It exists to answer one question the owner has to decide:
/// whether the app can leave the prebuilt-PDFium notice chain behind
/// (`docs/legal/PDF-VIEWER-REPLACEMENT.md`).
///
/// What this file can and cannot prove. The download, the states, the cleanup
/// and the page indicator are the shared shell's and are tested with a fake
/// network. The pdfx widget itself is pumped for real, with an injected
/// controller, so the wiring — pages reported, errors routed, controller
/// disposed — is exercised. **Rendering is not**: `pdfx` supports Android, iOS,
/// macOS, Windows and web, so on this Linux test host `PdfDocument.openFile`
/// has no Linux implementation at all. Fidelity,
/// Arabic shaping, scanned files and zoom need a device (see
/// `docs/project/DEVICE-SMOKE-TEST.md`, check 11).
const _pdf = [0x25, 0x50, 0x44, 0x46, 0x2d, 0x31, 0x2e, 0x34, 0x0a];

void main() {
  late Directory temp;
  setUp(() => temp = Directory.systemTemp.createTempSync('pdfx_preview_test_'));
  tearDown(() {
    if (temp.existsSync()) temp.deleteSync(recursive: true);
  });

  Widget host(Widget child) => MaterialApp(
      home: Scaffold(body: SizedBox(width: 400, height: 700, child: child)));

  group('the engine is selectable without touching code', () {
    test('the build define knows it', () {
      expect(BuildDefines.pdfPreviewEngines, contains('platform'));
      // The default must not move: D-021 replaces a viewer only when
      // equivalence has been verified, and no device has run either candidate.
      expect(BuildDefines.pdfPreviewEngine, 'syncfusion');
    });

    test('the release validator accepts it and still refuses anything else',
        () {
      List<String> engineErrors(String value) => validateBuildDefines(
            <String, Object?>{'PDF_PREVIEW_ENGINE': value},
          )
              .issues
              .errors
              .where((i) => i.field == 'PDF_PREVIEW_ENGINE')
              .map((i) => i.code)
              .toList();

      expect(engineErrors('platform'), isEmpty);
      expect(engineErrors('pdfium'), isNotEmpty,
          reason: 'an unknown engine must never reach a build');
    });

    test('resolve() returns the platform preview for it', () {
      final w = PdfPreview.resolve('platform',
          url: 'https://cdn.test/a.pdf', fileName: 'a');
      expect(w, isA<PlatformPdfPreview>());
      // And the other two are unchanged.
      expect(
          PdfPreview.resolve('native',
              url: 'https://cdn.test/a.pdf', fileName: 'a'),
          isA<NativePdfPreview>());
      expect(
          PdfPreview.resolve('syncfusion',
              url: 'https://cdn.test/a.pdf', fileName: 'a'),
          isA<SyncfusionPdfPreview>());
    });
  });

  group('the pdfx viewer wiring', () {
    testWidgets('builds the pinch viewer and reports the page count',
        (tester) async {
      final file = File('${temp.path}/a.pdf')..writeAsBytesSync(_pdf);
      String? openedPath;
      final controller =
          PdfControllerPinch(document: Completer<PdfDocument>().future);
      await tester.pumpWidget(host(PlatformPdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'Atlas',
        downloader:
            _FakeDownloader((uri, {onProgress, cancelToken}) async => file),
        viewBuilder: pdfxViewBuilder(controllerFactory: (path) {
          openedPath = path;
          return controller;
        }),
      )));
      await tester.pumpAndSettle();

      // The viewer was given the *downloaded file*, never the URL: no bearer
      // token can reach a preview host, which is the shared downloader's rule.
      expect(openedPath, file.path);
      expect(find.byType(PdfViewPinch), findsOneWidget);

      // Pinch zoom is capped where the previous engine capped it, and the
      // scroll is continuous and vertical like the Syncfusion viewer.
      final view = tester.widget<PdfViewPinch>(find.byType(PdfViewPinch));
      expect(view.maxScale, 3.0);
      expect(view.minScale, 1.0);
      expect(view.scrollDirection, Axis.vertical);
    });

    testWidgets(
        'pdfx counts pages from one, and the indicator must not count it twice',
        (tester) async {
      final file = File('${temp.path}/pages.pdf')..writeAsBytesSync(_pdf);
      await tester.pumpWidget(host(PlatformPdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'n',
        downloader:
            _FakeDownloader((uri, {onProgress, cancelToken}) async => file),
        viewBuilder:
            pdfxViewBuilder(controllerFactory: (_) => _PagedController(12)),
      )));
      await tester.pumpAndSettle();
      final view = tester.widget<PdfViewPinch>(find.byType(PdfViewPinch));

      // pdfx reports 1 for the first page (PdfControllerPinch.initialPage = 1,
      // and jumpToPage refuses anything below 1), while the shared shell counts
      // from 0 like flutter_pdfview, whose Android and iOS sides both emit a
      // 0-based index. Whichever engine is selected, the reader must see the
      // page they are on.
      view.onPageChanged!(1);
      await tester.pump();
      expect(find.text('1 / 12'), findsOneWidget,
          reason: 'the first page must read 1, not 2');

      view.onPageChanged!(12);
      await tester.pump();
      expect(find.text('12 / 12'), findsOneWidget,
          reason: 'the last page of a 12-page document must not read 13 / 12');
    });

    testWidgets('a document error reaches the shell error state',
        (tester) async {
      final file = File('${temp.path}/b.pdf')..writeAsBytesSync(_pdf);
      await tester.pumpWidget(host(PlatformPdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'n',
        downloader:
            _FakeDownloader((uri, {onProgress, cancelToken}) async => file),
        viewBuilder: pdfxViewBuilder(
            controllerFactory: (path) => PdfControllerPinch(
                document: Future<PdfDocument>.error(
                    Exception('cannot open: password required')))),
      )));
      await tester.pumpAndSettle();
      // This is also the password case: both native sides of pdfx drop the
      // password (Android constructs `PdfRenderer(fileDescriptor)` with no
      // LoadParams; the Darwin side never calls unlockWithPassword), so a
      // protected file can only end here.
      expect(find.byIcon(Icons.error_outline), findsOneWidget);
      expect(find.byKey(const Key('pdf_preview_retry')), findsOneWidget);
      expect(find.byType(PdfViewPinch), findsNothing);
    });

    testWidgets('a loaded document reports its page count to the shell',
        (tester) async {
      final file = File('${temp.path}/loaded.pdf')..writeAsBytesSync(_pdf);
      final doc = _FakeDocument(pages: 7);
      await tester.pumpWidget(host(PlatformPdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'n',
        downloader:
            _FakeDownloader((uri, {onProgress, cancelToken}) async => file),
        viewBuilder: pdfxViewBuilder(
            controllerFactory: (_) =>
                PdfControllerPinch(document: Future<PdfDocument>.value(doc))),
      )));
      await tester.pumpAndSettle();

      // The count comes through onDocumentLoaded -> session.onRender; nothing
      // in this file exercised that adapter before, which is how the 1-based
      // page numbering slipped past review.
      expect(find.text('1 / 7'), findsOneWidget);
    });

    testWidgets(
        'closing the preview closes the native document, not just the controller',
        (tester) async {
      final file = File('${temp.path}/close.pdf')..writeAsBytesSync(_pdf);
      final doc = _FakeDocument(pages: 3);
      await tester.pumpWidget(host(PlatformPdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'n',
        downloader:
            _FakeDownloader((uri, {onProgress, cancelToken}) async => file),
        viewBuilder: pdfxViewBuilder(
            controllerFactory: (_) =>
                PdfControllerPinch(document: Future<PdfDocument>.value(doc))),
      )));
      await tester.pumpAndSettle();
      expect(doc.closed, isFalse);

      await tester.pumpWidget(host(const SizedBox()));
      await tester.pumpAndSettle();

      // PdfControllerPinch has no dispose() override of its own: disposing it
      // disposes a ValueNotifier and nothing else, and neither viewer in the
      // package ever calls PdfDocument.close(). So the file descriptor and the
      // native PdfRenderer stay open while the shell deletes the temporary
      // file underneath them — the inode's space is not reclaimed, and the
      // handles live until the engine detaches. Ten opens in a row is exactly
      // what check 11 of the device pass asks a tester to do.
      expect(doc.closed, isTrue,
          reason: 'the native document must be closed when the dialog closes');
    });

    testWidgets('the controller is disposed with the widget', (tester) async {
      final file = File('${temp.path}/c.pdf')..writeAsBytesSync(_pdf);
      final controller = _SpyController();
      await tester.pumpWidget(host(PlatformPdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'n',
        downloader:
            _FakeDownloader((uri, {onProgress, cancelToken}) async => file),
        viewBuilder: pdfxViewBuilder(controllerFactory: (_) => controller),
      )));
      await tester.pumpAndSettle();
      expect(controller.disposed, isFalse);

      await tester.pumpWidget(host(const SizedBox()));
      await tester.pumpAndSettle();
      // The native document handle has to be released when the dialog closes:
      // the shell deletes the file immediately afterwards, and a handle left
      // open on a deleted file is how a viewer leaks across repeated opens.
      expect(controller.disposed, isTrue);
    });
  });

  group('the shared shell still applies', () {
    testWidgets('a response that is not a PDF never reaches the viewer',
        (tester) async {
      await tester.pumpWidget(host(PlatformPdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'n',
        downloader: _FakeDownloader((uri, {onProgress, cancelToken}) async =>
            throw const PdfPreviewException(PdfPreviewFailure.notPdf)),
        viewBuilder: (context, session) => const Text('VIEWER'),
      )));
      await tester.pumpAndSettle();
      expect(find.text('VIEWER'), findsNothing);
      expect(find.byIcon(Icons.error_outline), findsOneWidget);
    });

    testWidgets('the temporary file is deleted when the preview closes',
        (tester) async {
      final file = File('${temp.path}/d.pdf')..writeAsBytesSync(_pdf);
      await tester.pumpWidget(host(PlatformPdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'n',
        downloader:
            _FakeDownloader((uri, {onProgress, cancelToken}) async => file),
        viewBuilder: (context, session) => const Text('VIEWER'),
      )));
      await tester.pumpAndSettle();
      expect(file.existsSync(), isTrue);
      await tester.pumpWidget(host(const SizedBox()));
      await tester.pumpAndSettle();
      expect(file.existsSync(), isFalse);
    });
  });
}

class _FakeDownloader implements PdfFileDownloader {
  _FakeDownloader(this._impl);
  final Future<File> Function(Uri uri,
      {void Function(int received, int total)? onProgress,
      CancelToken? cancelToken}) _impl;

  @override
  Future<File> download(Uri uri,
          {void Function(int received, int total)? onProgress,
          CancelToken? cancelToken}) =>
      _impl(uri, onProgress: onProgress, cancelToken: cancelToken);
}

/// A document that records whether it was closed. `PdfDocument` is abstract
/// with a public constructor, so a fake needs no channel: pages are never
/// fetched here (the future never completes), which keeps the widget test to
/// the wiring it is about.
class _FakeDocument extends PdfDocument {
  _FakeDocument({required int pages})
      : super(sourceName: 'fake', id: 'fake-doc', pagesCount: pages);

  bool closed = false;

  @override
  Future<void> close() async {
    closed = true;
    isClosed = true;
  }

  @override
  Future<PdfPage> getPage(int pageNumber,
          {bool autoCloseAndroid = false}) async =>
      _FakePage(this, pageNumber);

  @override
  bool operator ==(Object other) => identical(this, other);

  @override
  int get hashCode => id.hashCode;
}

/// A page with a size and nothing else: the pinch viewer measures page 1
/// before it reports the document as loaded, and never renders in a test
/// because no texture is ever requested off-screen.
class _FakePage extends PdfPage {
  _FakePage(PdfDocument document, int pageNumber)
      : super(
          document: document,
          id: 'page-$pageNumber',
          pageNumber: pageNumber,
          width: 595,
          height: 842,
          autoCloseAndroid: false,
        );

  @override
  Future<void> close() async => isClosed = true;

  @override
  Future<PdfPageImage?> render({
    required double width,
    required double height,
    PdfPageImageFormat format = PdfPageImageFormat.jpeg,
    String? backgroundColor,
    Rect? cropRect,
    int quality = 100,
    bool forPrint = false,
    bool removeTempFile = true,
  }) async =>
      null;

  @override
  Future<PdfPageTexture> createTexture() => Completer<PdfPageTexture>().future;

  @override
  bool operator ==(Object other) => identical(this, other);

  @override
  int get hashCode => pageNumber;
}

/// A controller that reports a page count without a document: the Linux test
/// host cannot open a real one (pdfx has no Linux side), and the page
/// indicator only appears once a count is known.
class _PagedController extends PdfControllerPinch {
  _PagedController(this.pages)
      : super(document: Completer<PdfDocument>().future);

  final int pages;

  @override
  int? get pagesCount => pages;
}

class _SpyController extends PdfControllerPinch {
  _SpyController() : super(document: Completer<PdfDocument>().future);

  bool disposed = false;

  @override
  void dispose() {
    disposed = true;
    super.dispose();
  }
}
