/// PDF preview that renders with the **platform's own** renderer: Android's
/// `android.graphics.pdf.PdfRenderer` and Apple's `CGPDFDocument`/`CGPDFPage`,
/// through `pdfx` (MIT) — a package that ships **no native binary of its own**
/// and whose Android module declares only `kotlin-stdlib` and
/// `kotlinx-coroutines-core`, with no JitPack repository.
///
/// Why it exists (LIC-3 / OI-047, D-021). The app's two other engines both end
/// at a prebuilt PDFium: the Syncfusion viewer carries a commercial licence,
/// and `flutter_pdfview` links an unpinned JitPack artifact whose objects are
/// stripped and whose PDFium revision is undocumented, so a provably complete
/// NOTICE cannot be authored for it. This engine is the one candidate that ends
/// that chain, and it is wired here so the owner can decide on measurements
/// rather than on prose. It is **not** the default: `D-021` replaces a viewer
/// only when equivalence has been verified, and no device has run any of them.
///
/// What it gives up, measured rather than assumed: a password-protected file
/// cannot be opened. `pdfx` accepts a `password` in Dart, and **both** native
/// sides drop it — the Android side constructs `PdfRenderer(fileDescriptor)`
/// with no `LoadParams`, and the Darwin side never calls
/// `unlockWithPassword` — so such a file can only reach the error state. Text
/// selection and copy are not offered either, because pages are rasterised.
///
/// Everything around the viewer is the shared shell ([NativePdfPreview]): the
/// file is downloaded first with a bare Dio so no bearer token reaches a
/// preview host, checked to really be a PDF, size-capped, shown with a loading
/// and an error state with Retry, and deleted when the dialog closes.
/// Select with `--dart-define=PDF_PREVIEW_ENGINE=platform`.
library;

import 'dart:async';

import 'package:flutter/material.dart';
import 'package:pdfx/pdfx.dart' hide PdfViewBuilder;
import 'package:syriapharmacy/features/product_details/widgets/native_pdf_preview.dart';

/// Builds the pdfx controller for a downloaded file. Injectable because `pdfx`
/// supports Android, iOS, macOS, Windows and web only: there is no Linux
/// implementation, so on this project's test host a real document cannot be
/// opened and the wiring can only be exercised with a controller the test
/// supplies. (`PdfDocument.openFile` does call `assertHasPdfSupport()`, but
/// without awaiting it, so the failure arrives as an out-of-band async error
/// rather than before the channel call.)
typedef PdfxControllerFactory = PdfControllerPinch Function(String filePath);

PdfControllerPinch defaultPdfxControllerFactory(String filePath) =>
    PdfControllerPinch(document: PdfDocument.openFile(filePath));

/// A [PdfViewBuilder] that renders with pdfx's pinch viewer: continuous
/// vertical scroll and pinch zoom, which is what the Syncfusion viewer does
/// and what `flutter_pdfview` only approximated.
PdfViewBuilder pdfxViewBuilder({
  PdfxControllerFactory controllerFactory = defaultPdfxControllerFactory,
}) =>
    (context, session) =>
        PdfxView(session: session, controllerFactory: controllerFactory);

class PdfxView extends StatefulWidget {
  const PdfxView({
    super.key,
    required this.session,
    this.controllerFactory = defaultPdfxControllerFactory,
  });

  final PdfViewSession session;
  final PdfxControllerFactory controllerFactory;

  @override
  State<PdfxView> createState() => _PdfxViewState();
}

class _PdfxViewState extends State<PdfxView> {
  late final PdfControllerPinch _controller =
      widget.controllerFactory(widget.session.filePath);

  @override
  void dispose() {
    // `PdfControllerPinch` has no `dispose()` of its own: the inherited one
    // disposes a ValueNotifier, and neither viewer in the package ever calls
    // `PdfDocument.close()`. So disposing the controller alone leaves the
    // native document open — on Android a `ParcelFileDescriptor` and a
    // `PdfRenderer` registered until the engine detaches — while the shell
    // deletes the temporary file underneath it, which also keeps the inode's
    // disk space. Ten opens in a row is what the device pass asks for, so the
    // document is closed here, after the controller.
    final document = _controller.document;
    _controller.dispose();
    unawaited(document.then((d) => d.close()).catchError((Object _) {}));
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return PdfViewPinch(
      controller: _controller,
      // Matches the cap the other engines use; pdfx's own default (20x) is
      // far past anything useful for a product preview.
      minScale: 1,
      maxScale: 3,
      scrollDirection: Axis.vertical,
      backgroundDecoration: const BoxDecoration(color: Colors.white),
      onDocumentLoaded: (document) =>
          widget.session.onRender(document.pagesCount),
      // pdfx counts pages from 1 (`PdfControllerPinch.initialPage = 1`, and
      // `jumpToPage` refuses anything below it); the shared shell counts from 0,
      // which is flutter_pdfview's convention on both of its native sides. The
      // shell renders `page + 1`, so handing pdfx's number straight through
      // would show "13 / 12" on the last page of a twelve-page document.
      onPageChanged: (page) =>
          widget.session.onPageChanged(page - 1, _controller.pagesCount),
      onDocumentError: widget.session.onError,
    );
  }
}

/// The whole preview on the platform renderer: the shared shell with pdfx as
/// its viewer.
class PlatformPdfPreview extends StatelessWidget {
  const PlatformPdfPreview({
    super.key,
    required this.url,
    required this.fileName,
    this.downloader,
    this.viewBuilder,
  });

  final String url;
  final String fileName;

  /// Defaults to the shell's `DioPdfDownloader`.
  final PdfFileDownloader? downloader;

  /// Defaults to [pdfxViewBuilder]; tests pass a fake viewer or a fake
  /// controller factory.
  final PdfViewBuilder? viewBuilder;

  @override
  Widget build(BuildContext context) => NativePdfPreview(
        url: url,
        fileName: fileName,
        downloader: downloader,
        viewBuilder: viewBuilder ?? pdfxViewBuilder(),
      );
}
