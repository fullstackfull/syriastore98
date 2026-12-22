import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/features/product_details/widgets/native_pdf_preview.dart';
import 'package:syriapharmacy/features/product_details/widgets/platform_pdf_preview.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/utill/custom_themes.dart';
import 'package:syriapharmacy/utill/dimensions.dart';
import 'package:syncfusion_flutter_pdfviewer/pdfviewer.dart';
import 'package:syncfusion_flutter_core/theme.dart';

/// The digital-product PDF preview. Which viewer opens is a build-time choice
/// (`--dart-define=PDF_PREVIEW_ENGINE=syncfusion|native|platform`, LIC-3,
/// D-021): the default is still the Syncfusion viewer, because neither
/// candidate has been compared on a device. The candidates are
/// [NativePdfPreview] (`flutter_pdfview`, MIT, but a prebuilt PDFium behind it)
/// and [PlatformPdfPreview] (`pdfx`, MIT, the platform's own renderer and no
/// native binary — the one that ends the PDFium notice chain, OI-047). When a
/// device has settled it, the default flips and the Syncfusion packages go.
class PdfPreview extends StatelessWidget {
  final String url;
  final String fileName;

  /// Overrides the build-time engine (tests).
  final String? engine;
  const PdfPreview(
      {super.key, required this.url, required this.fileName, this.engine});

  /// The widget for [engine]; an unknown value falls back to today's viewer
  /// (the release validator rejects unknown values before they ship).
  static Widget resolve(String engine,
      {required String url, required String fileName}) {
    switch (engine.trim().toLowerCase()) {
      case 'native':
        return NativePdfPreview(url: url, fileName: fileName);
      case 'platform':
        return PlatformPdfPreview(url: url, fileName: fileName);
      default:
        return SyncfusionPdfPreview(url: url, fileName: fileName);
    }
  }

  @override
  Widget build(BuildContext context) =>
      resolve(engine ?? BuildDefines.pdfPreviewEngine,
          url: url, fileName: fileName);
}

/// What a bounded preview hands to the viewer: the document, and the two
/// callbacks the viewer reports back through.
class SyncfusionMemorySession {
  const SyncfusionMemorySession({
    required this.bytes,
    required this.onFailed,
    required this.onLoaded,
  });

  final Uint8List bytes;

  /// The document could not be opened. Syncfusion reports this once for the
  /// whole document (`onDocumentLoadFailed`); unlike AndroidPdfViewer it has
  /// no per-page error, so there is no page-level case to keep open here.
  final void Function() onFailed;
  final void Function() onLoaded;
}

typedef SyncfusionMemoryViewBuilder = Widget Function(
    BuildContext context, SyncfusionMemorySession session);

/// The real viewer, over bytes already in hand.
///
/// Every option the network constructor takes is a field of the same widget —
/// text selection, the password dialog, hyperlinks, page navigation, zoom —
/// and both constructors go on through one `_source.getBytes` path. Nothing
/// about the document changes by arriving in memory.
Widget defaultSyncfusionMemoryViewBuilder(
        BuildContext context, SyncfusionMemorySession session) =>
    SfPdfViewerTheme(
      data: const SfPdfViewerThemeData(backgroundColor: Colors.white),
      child: SfPdfViewer.memory(
        session.bytes,
        onDocumentLoadFailed: (_) => session.onFailed(),
        onDocumentLoaded: (_) => session.onLoaded(),
      ),
    );

class SyncfusionPdfPreview extends StatefulWidget {
  const SyncfusionPdfPreview({
    super.key,
    required this.url,
    required this.fileName,
    this.bounded,
    this.loader,
    this.memoryViewBuilder = defaultSyncfusionMemoryViewBuilder,
  });

  final String url;
  final String fileName;

  /// Fetch the document with the app's bounded downloader instead of letting
  /// the package do it (OI-066). Null — the normal case — means
  /// [BuildDefines.pdfPreviewBounded], which is off; tests pass it directly.
  ///
  /// Resolved in the state rather than here so this constructor stays `const`
  /// for the call sites that use it that way.
  final bool? bounded;

  /// Defaults to [DioPdfDownloader]; only used when [bounded].
  final PdfBytesLoader? loader;
  final SyncfusionMemoryViewBuilder memoryViewBuilder;

  @override
  State<SyncfusionPdfPreview> createState() => _SyncfusionPdfPreviewState();
}

class _SyncfusionPdfPreviewState extends State<SyncfusionPdfPreview> {
  /// Whether this preview fetches the document itself (OI-066).
  bool get _bounded => widget.bounded ?? BuildDefines.pdfPreviewBounded;

  // The GlobalKey<SfPdfViewerState> that used to be the viewer's key is gone:
  // nothing ever read `currentState` through it, and the key the viewer needs
  // now is one that CHANGES on retry, so the widget is rebuilt and fetches
  // again instead of being moved with its error intact.

  /// Set when the viewer reports that it could not open the document.
  ///
  /// `SfPdfViewer` guards every failure branch of its loader with
  /// `if (widget.onDocumentLoadFailed != null)`, so without this callback a
  /// failure only flipped the viewer's private error flag and its build
  /// rendered an empty `Container` — against our white theme, a blank white
  /// panel with no reason and no way out. The other two engines both show a
  /// message and a retry.
  bool _failed = false;

  /// Bumped on retry, so the viewer below is a new widget that fetches again
  /// rather than the same one holding its error.
  int _attempt = 0;

  /// Bounded mode only: the document, once it has been fetched.
  ///
  /// Held as **one instance** for the life of the preview, deliberately.
  /// `BytePDFSource` (the package's memory source) declares no `operator ==`,
  /// so `_compareDocument` falls back to identity, finds the rebuilt source
  /// unequal and compares the two byte lists element by element. Equal bytes
  /// mean it does not reload — the page, zoom and scroll survive — but a new
  /// list each rebuild would pay that O(n) compare every time, on up to
  /// 50 MiB. Verified in syncfusion_flutter_pdfviewer-32.2.9,
  /// `pdfviewer.dart:1494-1511` and `common/pdf_source.dart:80-92`.
  Uint8List? _bytes;

  /// Bounded mode only: how much of the document has arrived, when the host
  /// says how long it is. The package's own network path shows a progress bar
  /// with no value at all.
  double? _progress;

  /// Bounded mode only: which failure to name. The unbounded viewer reports
  /// one undifferentiated failure, so it keeps the generic message.
  PdfPreviewFailure _reason = PdfPreviewFailure.rendering;

  CancelToken _token = CancelToken();

  late final PdfBytesLoader _loader = widget.loader ?? DioPdfDownloader();

  @override
  void initState() {
    super.initState();
    if (_bounded) _fetch();
  }

  @override
  void dispose() {
    // Stops the transfer. This is the behaviour OI-066 is about: the package
    // offers no way to do it, so closing the sheet left the socket running.
    _token.cancel('closed');
    super.dispose();
  }

  void _retry() {
    if (!mounted) return;
    setState(() {
      _failed = false;
      _attempt++;
      _bytes = null;
      _progress = null;
    });
    if (_bounded) _fetch();
  }

  /// Fetches the document under the app's own bounds and keeps the bytes.
  ///
  /// The loader leaves nothing on disk — the viewer takes bytes, so a
  /// temporary file would only be another copy of somebody's purchase on the
  /// device.
  Future<void> _fetch() async {
    _token = CancelToken();
    final token = _token;
    final uri = Uri.tryParse(widget.url);
    if (uri == null || (uri.scheme != 'http' && uri.scheme != 'https')) {
      _fail(PdfPreviewFailure.network);
      return;
    }
    try {
      final bytes = await _loader.loadBytes(
        uri,
        cancelToken: token,
        onProgress: (received, total) {
          if (!mounted || token.isCancelled || total <= 0) return;
          setState(() => _progress = received / total);
        },
      );
      if (!mounted || token.isCancelled) return;
      setState(() {
        _bytes = bytes;
        _failed = false;
      });
    } on PdfPreviewException catch (e) {
      if (e.failure != PdfPreviewFailure.cancelled) _fail(e.failure);
    } catch (_) {
      _fail(PdfPreviewFailure.network);
    }
  }

  void _fail(PdfPreviewFailure reason) {
    if (!mounted) return;
    setState(() {
      _failed = true;
      _reason = reason;
    });
  }

  /// The message for a bounded failure. The same keys the other two engines
  /// use, so nothing new has to be translated.
  String get _messageKey {
    if (!_bounded) return 'pdf_preview_failed';
    return switch (_reason) {
      PdfPreviewFailure.network => 'pdf_preview_network',
      PdfPreviewFailure.tooLarge => 'pdf_preview_too_large',
      _ => 'pdf_preview_failed',
    };
  }

  @override
  Widget build(BuildContext context) {
    return Container(
      height: MediaQuery.of(context).size.height * 0.8,
      width: MediaQuery.of(context).size.height * 0.9,
      padding: const EdgeInsets.all(Dimensions.paddingSizeSmall),
      decoration: BoxDecoration(
          color: Theme.of(context).hintColor.withValues(alpha: 0.50),
          borderRadius: BorderRadius.circular(Dimensions.radiusDefault)),
      child: Column(
        children: [
          Row(
            children: [
              Expanded(
                child: Text(widget.fileName,
                    style: titilliumSemiBold.copyWith(
                        fontSize: Dimensions.fontSizeLarge),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis),
              ),
              const SizedBox(width: Dimensions.paddingSizeSmall),
              SizedBox(
                  height: 20,
                  width: 20,
                  child: IconButton(
                      padding: EdgeInsets.zero,
                      onPressed: () =>
                          Navigator.of(context, rootNavigator: true).pop(),
                      icon: Icon(
                        Icons.close,
                        color: Theme.of(context).hintColor,
                        size: 20,
                      ))),
            ],
          ),
          const SizedBox(height: Dimensions.paddingSizeDefault),
          Expanded(
            child: _failed
                ? _failure(context)
                : _bounded
                    ? _boundedBody(context)
                    : SfPdfViewerTheme(
                        data: const SfPdfViewerThemeData(
                          backgroundColor: Colors.white,
                        ),
                        child: SfPdfViewer.network(
                          widget.url,
                          key: ValueKey<int>(_attempt),
                          onDocumentLoadFailed: (_) {
                            // The details carry the viewer's own description;
                            // it names paths and URLs, so it is not shown and
                            // not logged (.claude/rules/security.md).
                            if (mounted) setState(() => _failed = true);
                          },
                          onDocumentLoaded: (_) {
                            if (mounted && _failed) {
                              setState(() => _failed = false);
                            }
                          },
                        ),
                      ),
          )
        ],
      ),
    );
  }

  /// Loading, then the viewer over the bytes we fetched.
  Widget _boundedBody(BuildContext context) {
    final bytes = _bytes;
    if (bytes == null) {
      return Center(child: CircularProgressIndicator(value: _progress));
    }
    return widget.memoryViewBuilder(
      context,
      SyncfusionMemorySession(
        bytes: bytes,
        onFailed: () => _fail(PdfPreviewFailure.rendering),
        onLoaded: () {
          if (mounted && _failed) setState(() => _failed = false);
        },
      ),
    );
  }

  Widget _failure(BuildContext context) => Container(
        color: Colors.white,
        alignment: Alignment.center,
        padding: const EdgeInsets.all(Dimensions.paddingSizeDefault),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(Icons.error_outline,
                size: 40, color: Theme.of(context).hintColor),
            const SizedBox(height: Dimensions.paddingSizeSmall),
            Text(
              getTranslated(_messageKey, context) ?? _messageKey,
              key: const Key('pdf_preview_error'),
              textAlign: TextAlign.center,
              style: titilliumRegular.copyWith(color: Colors.black87),
            ),
            const SizedBox(height: Dimensions.paddingSizeDefault),
            TextButton(
              key: const Key('pdf_preview_retry'),
              onPressed: _retry,
              child: Text(getTranslated('retry', context) ?? 'retry'),
            ),
          ],
        ),
      );
}
