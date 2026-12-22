import 'dart:async';
import 'dart:io';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_pdfview/flutter_pdfview.dart';
import 'package:path_provider/path_provider.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/utill/custom_themes.dart';
import 'package:syriapharmacy/utill/dimensions.dart';

/// PDF preview on `flutter_pdfview` (MIT; PDFKit on iOS, a PDFium wrapper on
/// Android) instead of the Syncfusion viewer (LIC-3, D-021).
///
/// Selected by `--dart-define=PDF_PREVIEW_ENGINE=native`; the default stays the
/// Syncfusion viewer until rendering has been compared on a device (the owner's
/// rule: replace only when equivalence is verified). Everything around the
/// native view is tested without a device; the view itself is not.
///
/// What it does differently from the Syncfusion widget, on purpose:
/// * the file is downloaded first, with a bare Dio, so no bearer token is ever
///   sent to a preview host, and checked to be a PDF (the app only tests that
///   the URL contains ".pdf", so an HTML sign-in page can arrive);
/// * there is a size cap, a loading state, and an error state with Retry
///   (the Syncfusion widget wired no error callback at all);
/// * the temporary file is deleted when the dialog closes, and stale ones left
///   by a killed process are swept before the next download.
/// Not replicated: text selection and copy, the page-jump dialog, the link
/// confirmation dialog, and a password prompt (a protected PDF shows the error
/// state). See docs/legal/ASSET-PROVENANCE.md and the backlog entry LIC-3.

enum PdfPreviewFailure { network, notPdf, tooLarge, rendering, cancelled }

class PdfPreviewException implements Exception {
  const PdfPreviewException(this.failure);
  final PdfPreviewFailure failure;

  @override
  String toString() => 'PdfPreviewException(${failure.name})';
}

/// Fetches a PDF as bytes, leaving nothing on disk.
///
/// For a viewer that takes the document in memory (the bounded Syncfusion
/// path, OI-066). Keeping the temporary file's whole life inside the
/// downloader means the widget has no file to forget: a preview document left
/// in the cache directory is one more copy of somebody's purchase on the
/// device.
abstract interface class PdfBytesLoader {
  Future<Uint8List> loadBytes(
    Uri uri, {
    void Function(int received, int total)? onProgress,
    CancelToken? cancelToken,
  });
}

/// Fetches a PDF to a local file.
abstract interface class PdfFileDownloader {
  Future<File> download(
    Uri uri, {
    void Function(int received, int total)? onProgress,
    CancelToken? cancelToken,
  });
}

class DioPdfDownloader implements PdfFileDownloader, PdfBytesLoader {
  DioPdfDownloader({
    Dio? dio,
    Future<Directory> Function()? tempDir,
    this.maxBytes = 50 * 1024 * 1024,
  })  : _dio = dio ?? Dio(defaultOptions),
        _tempDir = tempDir ?? getTemporaryDirectory;

  /// The bounds a preview download runs under.
  ///
  /// Named so a test can assert them: they are the whole point of this class
  /// (OI-066), and the package the default engine uses sets none of them.
  static BaseOptions get defaultOptions => BaseOptions(
        connectTimeout: const Duration(seconds: 30),
        receiveTimeout: const Duration(seconds: 60),
      );

  static const String filePrefix = 'pdf_preview_';

  /// Paths this process is downloading to, or has handed to a live preview.
  ///
  /// [_sweep] exists to remove preview files left behind by an earlier run,
  /// and it used to remove every one it found. Each preview builds its own
  /// downloader, so nothing told a new one which file another was writing to
  /// or still showing: opening a second preview unlinked the first one's file
  /// under its renderer, and unlinked an in-flight download whose writer then
  /// finished into a path that no longer existed.
  static final Set<String> _ours = <String>{};

  final Dio _dio;
  final Future<Directory> Function() _tempDir;

  /// Largest file accepted, in bytes.
  final int maxBytes;

  @override
  Future<File> download(
    Uri uri, {
    void Function(int received, int total)? onProgress,
    CancelToken? cancelToken,
  }) async {
    final dir = await _tempDir();
    _sweep(dir);
    final path =
        '${dir.path}/$filePrefix${DateTime.now().microsecondsSinceEpoch}.pdf';
    _ours.add(path);
    final token = cancelToken ?? CancelToken();
    var tooLarge = false;
    try {
      await _dio.download(
        uri.toString(),
        path,
        cancelToken: token,
        onReceiveProgress: (received, total) {
          if (!tooLarge && (received > maxBytes || total > maxBytes)) {
            tooLarge = true;
            token.cancel('too large');
          }
          onProgress?.call(received, total);
        },
        options: Options(
          headers: const {'Accept': 'application/pdf'},
          validateStatus: (status) => status == 200,
        ),
      );
    } on DioException catch (e) {
      _delete(path);
      if (tooLarge) throw const PdfPreviewException(PdfPreviewFailure.tooLarge);
      if (CancelToken.isCancel(e)) {
        throw const PdfPreviewException(PdfPreviewFailure.cancelled);
      }
      throw const PdfPreviewException(PdfPreviewFailure.network);
    } on FileSystemException {
      _delete(path);
      throw const PdfPreviewException(PdfPreviewFailure.network);
    }

    final file = File(path);
    final bool isPdf;
    try {
      isPdf = _looksLikePdf(file);
    } on FileSystemException {
      // The file we just wrote cannot be read back: it was unlinked while the
      // download ran, or the directory turned unreadable. This used to throw
      // out of download(), past its PdfPreviewException contract, and the
      // caller's generic catch reported a network failure on a document that
      // had arrived intact.
      _delete(path);
      throw const PdfPreviewException(PdfPreviewFailure.rendering);
    }
    if (!isPdf) {
      _delete(path);
      throw const PdfPreviewException(PdfPreviewFailure.notPdf);
    }
    return file;
  }

  @override
  Future<Uint8List> loadBytes(
    Uri uri, {
    void Function(int received, int total)? onProgress,
    CancelToken? cancelToken,
  }) async {
    final file =
        await download(uri, onProgress: onProgress, cancelToken: cancelToken);
    try {
      return await file.readAsBytes();
    } on FileSystemException {
      throw const PdfPreviewException(PdfPreviewFailure.rendering);
    } finally {
      _delete(file.path);
    }
  }

  /// A PDF starts with `%PDF-` (the format allows a little junk before it).
  bool _looksLikePdf(File file) {
    final raf = file.openSync();
    try {
      final head = raf.readSync(1024);
      const magic = [0x25, 0x50, 0x44, 0x46, 0x2d];
      for (var i = 0; i + magic.length <= head.length; i++) {
        var ok = true;
        for (var j = 0; j < magic.length; j++) {
          if (head[i + j] != magic[j]) {
            ok = false;
            break;
          }
        }
        if (ok) return true;
      }
      return false;
    } finally {
      raf.closeSync();
    }
  }

  void _sweep(Directory dir) {
    // Paths this process no longer has on disk need no protecting, and the set
    // would otherwise grow by one entry per preview for the life of the app.
    _ours.removeWhere((p) => !File(p).existsSync());
    try {
      for (final e in dir.listSync()) {
        final name = e.path.split(Platform.pathSeparator).last;
        if (e is File && name.startsWith(filePrefix) && name.endsWith('.pdf')) {
          if (_ours.contains(e.path)) continue;
          e.deleteSync();
        }
      }
    } on FileSystemException {
      // best effort: a stale preview file is only wasted space
    }
  }

  void _delete(String path) {
    _ours.remove(path);
    try {
      final f = File(path);
      if (f.existsSync()) f.deleteSync();
    } on FileSystemException {
      // best effort
    }
  }
}

/// What the viewer builder gets: the file and the callbacks to report back.
class PdfViewSession {
  const PdfViewSession({
    required this.filePath,
    required this.onRender,
    required this.onPageChanged,
    required this.onError,
    required this.onPageError,
  });

  final String filePath;
  final void Function(int? pages) onRender;
  final void Function(int? page, int? total) onPageChanged;

  /// The document could not be opened at all.
  final void Function(Object? error) onError;

  /// One page could not be rasterised, with the document still open.
  ///
  /// AndroidPdfViewer raises this from `PdfFile.openPage`, after
  /// `DecodingAsyncTask` has opened the document, so every other page still
  /// renders. It used to be routed into [onError], which unmounted the viewer
  /// and replaced a working document with the failure state.
  final void Function(int? page, Object? error) onPageError;
}

typedef PdfViewBuilder = Widget Function(
    BuildContext context, PdfViewSession session);

/// The real viewer. Prefers a file path over bytes (bytes are hashed on the UI
/// isolate and copied through the platform-view parameters).
Widget defaultPdfViewBuilder(BuildContext context, PdfViewSession session) {
  return PDFView(
    filePath: session.filePath,
    backgroundColor: Colors.white,
    fitPolicy: FitPolicy.WIDTH,
    minZoom: 1,
    maxZoom: 3,
    enableSwipe: true,
    swipeHorizontal: false,
    nightMode: false,
    onRender: session.onRender,
    onPageChanged: session.onPageChanged,
    onError: session.onError,
    onPageError: session.onPageError,
  );
}

class NativePdfPreview extends StatefulWidget {
  const NativePdfPreview({
    super.key,
    required this.url,
    required this.fileName,
    this.downloader,
    this.viewBuilder = defaultPdfViewBuilder,
  });

  final String url;
  final String fileName;

  /// Defaults to [DioPdfDownloader].
  final PdfFileDownloader? downloader;
  final PdfViewBuilder viewBuilder;

  @override
  State<NativePdfPreview> createState() => _NativePdfPreviewState();
}

enum _Phase { loading, ready, failed }

class _NativePdfPreviewState extends State<NativePdfPreview> {
  late final PdfFileDownloader _downloader =
      widget.downloader ?? DioPdfDownloader();
  CancelToken _token = CancelToken();
  _Phase _phase = _Phase.loading;
  PdfPreviewFailure _failure = PdfPreviewFailure.rendering;
  File? _file;
  double? _progress;
  int? _pages;
  int _page = 0;

  /// Pages the renderer could not draw. The document stays open.
  final Set<int> _pageErrors = <int>{};

  @override
  void initState() {
    super.initState();
    _start();
  }

  @override
  void dispose() {
    _token.cancel('closed');
    _discardFile();
    super.dispose();
  }

  void _discardFile() {
    final f = _file;
    _file = null;
    if (f == null) return;
    try {
      if (f.existsSync()) f.deleteSync();
    } on FileSystemException {
      // best effort
    }
  }

  Future<void> _start() async {
    _token = CancelToken();
    final token = _token;
    _discardFile();
    setState(() {
      _phase = _Phase.loading;
      _progress = null;
      _pages = null;
      _page = 0;
      _pageErrors.clear();
    });

    final uri = Uri.tryParse(widget.url);
    if (uri == null || (uri.scheme != 'http' && uri.scheme != 'https')) {
      _fail(PdfPreviewFailure.network);
      return;
    }
    try {
      final file = await _downloader.download(
        uri,
        cancelToken: token,
        onProgress: (received, total) {
          if (!mounted || token.isCancelled || total <= 0) return;
          setState(() => _progress = received / total);
        },
      );
      if (!mounted || token.isCancelled) {
        // Closed while downloading: nothing may be left behind.
        try {
          if (file.existsSync()) file.deleteSync();
        } on FileSystemException {
          // best effort
        }
        return;
      }
      setState(() {
        _file = file;
        _phase = _Phase.ready;
      });
    } on PdfPreviewException catch (e) {
      if (e.failure != PdfPreviewFailure.cancelled) _fail(e.failure);
    } catch (_) {
      _fail(PdfPreviewFailure.network);
    }
  }

  void _fail(PdfPreviewFailure failure) {
    if (!mounted) return;
    setState(() {
      _failure = failure;
      _phase = _Phase.failed;
    });
  }

  String _message(BuildContext context) {
    final key = switch (_failure) {
      PdfPreviewFailure.network => 'pdf_preview_network',
      PdfPreviewFailure.tooLarge => 'pdf_preview_too_large',
      _ => 'pdf_preview_failed',
    };
    return getTranslated(key, context) ?? key;
  }

  Widget _body(BuildContext context) {
    switch (_phase) {
      case _Phase.loading:
        return Center(child: CircularProgressIndicator(value: _progress));
      case _Phase.failed:
        return Center(
          child: Padding(
            padding: const EdgeInsets.all(Dimensions.paddingSizeDefault),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(Icons.error_outline,
                    size: 40, color: Theme.of(context).hintColor),
                const SizedBox(height: Dimensions.paddingSizeSmall),
                Text(_message(context),
                    textAlign: TextAlign.center,
                    style: titilliumRegular.copyWith(color: Colors.black87)),
                const SizedBox(height: Dimensions.paddingSizeDefault),
                TextButton(
                  key: const Key('pdf_preview_retry'),
                  onPressed: _start,
                  child: Text(getTranslated('retry', context) ?? 'retry'),
                ),
              ],
            ),
          ),
        );
      case _Phase.ready:
        return Stack(
          children: [
            Positioned.fill(
              child: widget.viewBuilder(
                context,
                PdfViewSession(
                  filePath: _file!.path,
                  onRender: (pages) {
                    if (mounted) setState(() => _pages = pages);
                  },
                  onPageChanged: (page, total) {
                    if (!mounted) return;
                    setState(() {
                      _page = page ?? 0;
                      _pages = total ?? _pages;
                    });
                  },
                  onError: (_) => _fail(PdfPreviewFailure.rendering),
                  onPageError: (page, _) {
                    if (!mounted || page == null) return;
                    setState(() => _pageErrors.add(page));
                  },
                ),
              ),
            ),
            if (_pages != null && _pages! > 0)
              PositionedDirectional(
                bottom: Dimensions.paddingSizeSmall,
                end: Dimensions.paddingSizeSmall,
                child: DecoratedBox(
                  decoration: BoxDecoration(
                      color: Colors.black54,
                      borderRadius: BorderRadius.circular(12)),
                  child: Padding(
                    padding:
                        const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                    // "4 / 12" is two number runs around a neutral separator.
                    // Under an Arabic (RTL) Directionality the bidi algorithm
                    // gives that separator the paragraph direction and the line
                    // is reordered to "12 / 4", telling the reader they are on
                    // page twelve of four. The numbers are a measurement, not
                    // prose: they are laid out left to right in every language.
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        if (_pageErrors.contains(_page)) ...[
                          const Icon(Icons.warning_amber_rounded,
                              key: Key('pdf_preview_page_error'),
                              color: Colors.white,
                              size: 14),
                          const SizedBox(width: 4),
                        ],
                        Text('${_page + 1} / $_pages',
                            textDirection: TextDirection.ltr,
                            style: const TextStyle(
                                color: Colors.white, fontSize: 12)),
                      ],
                    ),
                  ),
                ),
              ),
          ],
        );
    }
  }

  @override
  Widget build(BuildContext context) {
    // Same dialog chrome as the Syncfusion preview, so the caller is unchanged.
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
              child: ColoredBox(color: Colors.white, child: _body(context))),
        ],
      ),
    );
  }
}
