import 'dart:async';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/features/product_details/widgets/native_pdf_preview.dart';
import 'package:syriapharmacy/features/product_details/widgets/pdf_preview_flutter.dart';

import '../../helpers/fake_network.dart';

/// The `flutter_pdfview` based preview (LIC-3): download to a temporary file,
/// check it is really a PDF, hand the path to the native viewer, clean up.
/// Rendering itself needs a device; everything around it is tested here with a
/// fake network and a fake viewer.
const _pdf = [
  0x25,
  0x50,
  0x44,
  0x46,
  0x2d,
  0x31,
  0x2e,
  0x34,
  0x0a
]; // %PDF-1.4\n

void main() {
  late Directory temp;

  setUp(() {
    temp = Directory.systemTemp.createTempSync('pdf_preview_test_');
  });
  tearDown(() {
    if (temp.existsSync()) temp.deleteSync(recursive: true);
  });

  DioPdfDownloader downloader(FakeNetwork net, {int maxBytes = 1024 * 1024}) =>
      DioPdfDownloader(
        dio: Dio(BaseOptions(baseUrl: 'https://cdn.test'))
          ..httpClientAdapter = net,
        tempDir: () async => temp,
        maxBytes: maxBytes,
      );

  List<String> pdfFiles() => temp
      .listSync()
      .map((e) => e.path.split('/').last)
      .where((n) => n.startsWith('pdf_preview_'))
      .toList();

  group('DioPdfDownloader', () {
    test('downloads a PDF to a temporary file', () async {
      final net = FakeNetwork()..replyBytes('/doc.pdf', [..._pdf, 1, 2, 3]);
      final file =
          await downloader(net).download(Uri.parse('https://cdn.test/doc.pdf'));
      expect(file.existsSync(), isTrue);
      expect(file.readAsBytesSync(), [..._pdf, 1, 2, 3]);
      expect(file.path, startsWith(temp.path));
      expect(file.path, endsWith('.pdf'));
    });

    test('never sends credentials to the preview host', () async {
      final net = FakeNetwork()..replyBytes('/doc.pdf', _pdf);
      await downloader(net).download(Uri.parse('https://cdn.test/doc.pdf'));
      final r = net.last('/doc.pdf');
      expect(r.header('Authorization'), isNull);
      expect(r.header('Cookie'), isNull);
      expect(r.method, 'GET');
    });

    test('a non-200 answer fails and leaves no file', () async {
      final net = FakeNetwork()..reply('/doc.pdf', status: 404, json: null);
      await expectLater(
          downloader(net).download(Uri.parse('https://cdn.test/doc.pdf')),
          throwsA(isA<PdfPreviewException>()
              .having((e) => e.failure, 'failure', PdfPreviewFailure.network)));
      expect(pdfFiles(), isEmpty);
    });

    test('a login or error page that is not a PDF is rejected and deleted',
        () async {
      final net = FakeNetwork()
        ..reply('/doc.pdf', body: '<html>Please sign in</html>');
      await expectLater(
          downloader(net).download(Uri.parse('https://cdn.test/doc.pdf')),
          throwsA(isA<PdfPreviewException>()
              .having((e) => e.failure, 'failure', PdfPreviewFailure.notPdf)));
      expect(pdfFiles(), isEmpty);
    });

    test('a file over the size cap is rejected and deleted', () async {
      final net = FakeNetwork()
        ..replyBytes('/doc.pdf', [..._pdf, ...List.filled(5000, 7)]);
      await expectLater(
          downloader(net, maxBytes: 1000)
              .download(Uri.parse('https://cdn.test/doc.pdf')),
          throwsA(isA<PdfPreviewException>().having(
              (e) => e.failure, 'failure', PdfPreviewFailure.tooLarge)));
      expect(pdfFiles(), isEmpty);
    });

    test('an offline host is a network failure', () async {
      final net = FakeNetwork()
        ..failWith('/doc.pdf', DioExceptionType.connectionError);
      await expectLater(
          downloader(net).download(Uri.parse('https://cdn.test/doc.pdf')),
          throwsA(isA<PdfPreviewException>()
              .having((e) => e.failure, 'failure', PdfPreviewFailure.network)));
    });

    test('stale preview files from a killed process are swept first', () async {
      File('${temp.path}/pdf_preview_old.pdf').writeAsBytesSync(_pdf);
      File('${temp.path}/unrelated.txt').writeAsStringSync('keep');
      final net = FakeNetwork()..replyBytes('/doc.pdf', _pdf);
      await downloader(net).download(Uri.parse('https://cdn.test/doc.pdf'));
      expect(File('${temp.path}/pdf_preview_old.pdf').existsSync(), isFalse);
      expect(File('${temp.path}/unrelated.txt').existsSync(), isTrue);
    });
  });

  group('NativePdfPreview', () {
    Widget host(Widget child) => MaterialApp(
        home: Scaffold(body: SizedBox(width: 400, height: 700, child: child)));

    testWidgets('shows progress, then the viewer with the downloaded path',
        (tester) async {
      final gate = Completer<File>();
      String? viewed;
      await tester.pumpWidget(host(NativePdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'Anatomy Atlas',
        downloader:
            _FakeDownloader((uri, {onProgress, cancelToken}) => gate.future),
        viewBuilder: (context, session) {
          viewed = session.filePath;
          return const Text('VIEWER');
        },
      )));
      expect(find.byType(CircularProgressIndicator), findsOneWidget);
      expect(find.text('VIEWER'), findsNothing);
      expect(find.text('Anatomy Atlas'), findsOneWidget);

      final f = File('${temp.path}/a.pdf')..writeAsBytesSync(_pdf);
      gate.complete(f);
      await tester.pumpAndSettle();
      expect(find.text('VIEWER'), findsOneWidget);
      expect(viewed, f.path);
      expect(find.byType(CircularProgressIndicator), findsNothing);
    });

    testWidgets('a failure shows an error with a retry that downloads again',
        (tester) async {
      var attempts = 0;
      final file = File('${temp.path}/b.pdf')..writeAsBytesSync(_pdf);
      await tester.pumpWidget(host(NativePdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'n',
        downloader: _FakeDownloader((uri, {onProgress, cancelToken}) async {
          attempts++;
          if (attempts == 1) {
            throw const PdfPreviewException(PdfPreviewFailure.network);
          }
          return file;
        }),
        viewBuilder: (context, session) => const Text('VIEWER'),
      )));
      await tester.pumpAndSettle();
      expect(find.byIcon(Icons.error_outline), findsOneWidget);
      expect(find.text('VIEWER'), findsNothing);

      await tester.tap(find.byKey(const Key('pdf_preview_retry')));
      await tester.pumpAndSettle();
      expect(attempts, 2);
      expect(find.text('VIEWER'), findsOneWidget);
    });

    testWidgets('an error reported by the native viewer shows the error state',
        (tester) async {
      final file = File('${temp.path}/c.pdf')..writeAsBytesSync(_pdf);
      late PdfViewSession captured;
      await tester.pumpWidget(host(NativePdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'n',
        downloader:
            _FakeDownloader((uri, {onProgress, cancelToken}) async => file),
        viewBuilder: (context, session) {
          captured = session;
          return const Text('VIEWER');
        },
      )));
      await tester.pumpAndSettle();
      captured.onError('Password required or in incorrect format');
      await tester.pumpAndSettle();
      expect(find.byIcon(Icons.error_outline), findsOneWidget);
      expect(find.byKey(const Key('pdf_preview_retry')), findsOneWidget);
    });

    testWidgets('shows a page indicator once the viewer reports pages',
        (tester) async {
      final file = File('${temp.path}/d.pdf')..writeAsBytesSync(_pdf);
      late PdfViewSession captured;
      await tester.pumpWidget(host(NativePdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'n',
        downloader:
            _FakeDownloader((uri, {onProgress, cancelToken}) async => file),
        viewBuilder: (context, session) {
          captured = session;
          return const SizedBox.expand();
        },
      )));
      await tester.pumpAndSettle();
      captured.onRender(12);
      await tester.pump();
      expect(find.text('1 / 12'), findsOneWidget);
      captured.onPageChanged(4, 12);
      await tester.pump();
      expect(find.text('5 / 12'), findsOneWidget);
    });

    testWidgets('the page indicator reads left to right, even in an Arabic app',
        (tester) async {
      final file = File('${temp.path}/rtl.pdf')..writeAsBytesSync(_pdf);
      late PdfViewSession captured;
      await tester.pumpWidget(MaterialApp(
        home: Directionality(
          textDirection: TextDirection.rtl,
          child: Scaffold(
            body: SizedBox(
              width: 400,
              height: 700,
              child: NativePdfPreview(
                url: 'https://cdn.test/doc.pdf',
                fileName: 'n',
                downloader: _FakeDownloader(
                    (uri, {onProgress, cancelToken}) async => file),
                viewBuilder: (context, session) {
                  captured = session;
                  return const SizedBox.expand();
                },
              ),
            ),
          ),
        ),
      ));
      await tester.pumpAndSettle();
      captured.onPageChanged(3, 12);
      await tester.pump();

      // "4 / 12" is two number runs around a neutral separator. In an RTL
      // paragraph the bidi algorithm gives that separator the surrounding
      // direction and the line is reordered to "12 / 4" — the reader is told
      // they are on page 12 of 4. The indicator is shared shell code, so this
      // applies to all three engines; it has to be laid out explicitly.
      final text = tester.widget<Text>(find.text('4 / 12'));
      expect(text.textDirection, TextDirection.ltr,
          reason: 'an Arabic reader must not see the page numbers swapped');
    });

    testWidgets('the close button pops the dialog route', (tester) async {
      await tester.pumpWidget(MaterialApp(
        home: Builder(
          builder: (context) => TextButton(
            onPressed: () => showDialog<void>(
                context: context,
                builder: (_) => Dialog(
                        child: NativePdfPreview(
                      url: 'https://cdn.test/doc.pdf',
                      fileName: 'Doc',
                      downloader: _FakeDownloader((uri,
                              {onProgress, cancelToken}) =>
                          Completer<File>().future),
                      viewBuilder: (c, s) => const SizedBox(),
                    ))),
            child: const Text('open'),
          ),
        ),
      ));
      await tester.tap(find.text('open'));
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.text('Doc'), findsOneWidget);
      await tester.tap(find.byIcon(Icons.close));
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.text('Doc'), findsNothing);
    });

    testWidgets(
        'the temporary file is deleted and the download cancelled on dispose',
        (tester) async {
      final file = File('${temp.path}/e.pdf')..writeAsBytesSync(_pdf);
      await tester.pumpWidget(host(NativePdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'n',
        downloader:
            _FakeDownloader((uri, {onProgress, cancelToken}) async => file),
        viewBuilder: (context, session) => const Text('VIEWER'),
      )));
      await tester.pumpAndSettle();
      expect(file.existsSync(), isTrue);
      await tester.pumpWidget(const SizedBox());
      expect(file.existsSync(), isFalse);
    });

    testWidgets('a late download after dispose is discarded, not leaked',
        (tester) async {
      final gate = Completer<File>();
      CancelToken? token;
      await tester.pumpWidget(host(NativePdfPreview(
        url: 'https://cdn.test/doc.pdf',
        fileName: 'n',
        downloader: _FakeDownloader((uri, {onProgress, cancelToken}) {
          token = cancelToken;
          return gate.future;
        }),
        viewBuilder: (context, session) => const Text('VIEWER'),
      )));
      await tester.pumpWidget(const SizedBox());
      expect(token?.isCancelled, isTrue);
      final late = File('${temp.path}/late.pdf')..writeAsBytesSync(_pdf);
      gate.complete(late);
      await tester.pump();
      await tester.runAsync(
          () => Future<void>.delayed(const Duration(milliseconds: 20)));
      expect(late.existsSync(), isFalse);
    });

    testWidgets('only an http(s) URL is fetched', (tester) async {
      var called = false;
      await tester.pumpWidget(host(NativePdfPreview(
        url: 'file:///etc/passwd',
        fileName: 'n',
        downloader: _FakeDownloader((uri, {onProgress, cancelToken}) async {
          called = true;
          return File('${temp.path}/x.pdf');
        }),
        viewBuilder: (context, session) => const Text('VIEWER'),
      )));
      await tester.pumpAndSettle();
      expect(called, isFalse);
      expect(find.byIcon(Icons.error_outline), findsOneWidget);
    });
  });

  group('engine selection (PDF_PREVIEW_ENGINE)', () {
    Widget resolve(String engine) => PdfPreview.resolve(engine,
        url: 'https://cdn.test/a.pdf', fileName: 'n');

    test('the default engine is still the Syncfusion viewer', () {
      expect(BuildDefines.pdfPreviewEngine, 'syncfusion');
      expect(
          resolve(BuildDefines.pdfPreviewEngine), isA<SyncfusionPdfPreview>());
    });

    test('native selects the flutter_pdfview preview, in any case', () {
      for (final e in ['native', 'Native', ' NATIVE ']) {
        expect(resolve(e), isA<NativePdfPreview>(), reason: e);
      }
    });

    test('an unknown value keeps today\'s viewer', () {
      for (final e in ['', 'pdfx', 'syncfusion']) {
        expect(resolve(e), isA<SyncfusionPdfPreview>(), reason: e);
      }
    });
  });

  // The real flutter_pdfview widget, with the platform side mocked: proves the
  // Dart contract with the plugin (what the native view is told, and how its
  // callbacks reach the preview). Rendering itself needs a device.
  group('with the real PDFView (platform views mocked)', () {
    final messenger =
        TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    late List<Map<Object?, Object?>> created;
    late List<int> ids;

    setUp(() {
      created = [];
      ids = [];
      messenger.setMockMethodCallHandler(SystemChannels.platform_views,
          (call) async {
        if (call.method != 'create') return null;
        final args = call.arguments as Map<Object?, Object?>;
        final id = args['id']! as int;
        ids.add(id);
        final raw = args['params'] as Uint8List?;
        if (raw != null) {
          created.add(const StandardMessageCodec().decodeMessage(ByteData.view(
                  raw.buffer, raw.offsetInBytes, raw.lengthInBytes))!
              as Map<Object?, Object?>);
        }
        messenger.setMockMethodCallHandler(
            MethodChannel('plugins.endigo.io/pdfview_$id'), (c) async => null);
        return 0;
      });
    });
    tearDown(() {
      messenger.setMockMethodCallHandler(SystemChannels.platform_views, null);
      for (final id in ids) {
        messenger.setMockMethodCallHandler(
            MethodChannel('plugins.endigo.io/pdfview_$id'), null);
      }
    });

    Future<void> fromNative(int id, String method, Object? args) async {
      await messenger.handlePlatformMessage(
          'plugins.endigo.io/pdfview_$id',
          const StandardMethodCodec()
              .encodeMethodCall(MethodCall(method, args)),
          (_) {});
    }

    for (final platform in [TargetPlatform.android, TargetPlatform.iOS]) {
      testWidgets(
          'on $platform the native view gets the file path and reports back',
          (tester) async {
        final file = File('${temp.path}/real.pdf')..writeAsBytesSync(_pdf);
        await tester.pumpWidget(MaterialApp(
          home: Scaffold(
            body: SizedBox(
              width: 400,
              height: 700,
              child: NativePdfPreview(
                url: 'https://cdn.test/doc.pdf',
                fileName: 'Doc',
                downloader: _FakeDownloader(
                    (uri, {onProgress, cancelToken}) async => file),
              ),
            ),
          ),
        ));
        await tester.pumpAndSettle();

        expect(created, hasLength(1));
        expect(created.single['filePath'], file.path);
        expect(created.single['pdfData'], isNull,
            reason:
                'a path, never the bytes (they are hashed on the UI isolate)');

        await fromNative(ids.single, 'onRender', {'pages': 7});
        await fromNative(ids.single, 'onPageChanged', {'page': 2, 'total': 7});
        await tester.pump();
        expect(find.text('3 / 7'), findsOneWidget);

        await fromNative(ids.single, 'onError',
            {'error': 'Password required or incorrect password.'});
        await tester.pumpAndSettle();
        expect(find.byKey(const Key('pdf_preview_retry')), findsOneWidget);
      }, variant: TargetPlatformVariant.only(platform));

      // Session 11, Task C. `onPageError` is page-level: AndroidPdfViewer
      // raises it from PdfFile.openPage, after the document is open, and the
      // document stays open — only that page could not be rasterised (a
      // damaged image stream, a font the renderer rejects). Routing it into
      // the document-level handler unmounted a working viewer and replaced
      // the whole preview with "failed + Retry", losing the pages that render
      // perfectly well.
      testWidgets('on $platform one unrenderable page keeps the document open',
          (tester) async {
        final file = File('${temp.path}/pages.pdf')..writeAsBytesSync(_pdf);
        await tester.pumpWidget(MaterialApp(
          home: Scaffold(
            body: SizedBox(
              width: 400,
              height: 700,
              child: NativePdfPreview(
                url: 'https://cdn.test/doc.pdf',
                fileName: 'Doc',
                downloader: _FakeDownloader(
                    (uri, {onProgress, cancelToken}) async => file),
              ),
            ),
          ),
        ));
        await tester.pumpAndSettle();

        await fromNative(ids.single, 'onRender', {'pages': 7});
        await fromNative(ids.single, 'onPageChanged', {'page': 3, 'total': 7});
        await tester.pump();
        expect(find.text('4 / 7'), findsOneWidget);

        await fromNative(ids.single, 'onPageError',
            {'page': 3, 'error': 'Cannot render page 4'});
        await tester.pumpAndSettle();

        expect(find.byKey(const Key('pdf_preview_retry')), findsNothing,
            reason: 'one page failing is not the document failing; the other '
                'six render and the reader must keep them');
        expect(find.text('4 / 7'), findsOneWidget,
            reason: 'the viewer stays mounted on the page it was on');
        expect(find.byKey(const Key('pdf_preview_page_error')), findsOneWidget,
            reason: 'and the page that could not be drawn is marked, so a '
                'blank page does not read as a bug in the app');

        // Moving to a page that renders clears the mark.
        await fromNative(ids.single, 'onPageChanged', {'page': 4, 'total': 7});
        await tester.pumpAndSettle();
        expect(find.byKey(const Key('pdf_preview_page_error')), findsNothing);
      }, variant: TargetPlatformVariant.only(platform));
    }
  });

  /// Session 11, Task C. Two things about the temporary file, both of which
  /// show up only when more than one preview has been opened.
  ///
  /// * `_sweep` removed *every* `pdf_preview_*.pdf` in the shared temp
  ///   directory before starting a download. Each preview owns its own
  ///   downloader, so nothing told it which file another preview was writing
  ///   to or still showing.
  /// * The magic-byte check sat *after* the try/catch, so when the file was
  ///   gone (or unreadable) `openSync` threw a `FileSystemException` out of
  ///   `download`, past its documented `PdfPreviewException` contract. The
  ///   widget's generic `catch (_)` then told the user the network had failed
  ///   on a document that had downloaded perfectly, and neither `_delete`
  ///   call was reached, so the bytes stayed in the cache.
  group('the temporary file, with more than one preview open', () {
    test('a sweep leaves another preview\'s file alone', () async {
      final first = FakeNetwork()..replyBytes('/a.pdf', [..._pdf, 1, 2, 3]);
      final live =
          await downloader(first).download(Uri.parse('https://cdn.test/a.pdf'));
      expect(live.existsSync(), isTrue);

      // A second preview starts while the first is still on screen. Its sweep
      // runs before the request goes out, so holding the request is enough to
      // observe what the sweep did.
      final second = FakeNetwork()
        ..replyBytes('/b.pdf', [..._pdf, 4, 5, 6])
        ..holdPaths.add('/b.pdf');
      final pending =
          downloader(second).download(Uri.parse('https://cdn.test/b.pdf'));
      await pumpEventQueue();

      expect(live.existsSync(), isTrue,
          reason: "the second preview's sweep deleted the file the first one "
              'is showing; the renderer then has a path to nothing');

      second.release();
      final other = await pending;
      expect(other.existsSync(), isTrue);
      expect(other.path, isNot(live.path));
      expect(pdfFiles().length, 2);
    });

    test('a file that vanishes mid-download fails as a preview failure',
        () async {
      final dl = DioPdfDownloader(
        dio: Dio(BaseOptions(baseUrl: 'https://cdn.test'))
          ..httpClientAdapter = _DeletesWhileWriting(temp, [..._pdf, 7, 8, 9]),
        tempDir: () async => temp,
      );

      await expectLater(
        dl.download(Uri.parse('https://cdn.test/doc.pdf')),
        throwsA(isA<PdfPreviewException>()
            .having((e) => e.failure, 'failure', PdfPreviewFailure.rendering)),
        reason: 'download() promises PdfPreviewException and nothing else; a '
            'FileSystemException escaping it is reported to the user as a '
            'network failure',
      );
      expect(pdfFiles(), isEmpty,
          reason: 'whatever was written must not stay in the cache');
    });
  });
}

/// An adapter that unlinks the file dio is writing to, half way through the
/// body — what another preview's sweep does. The writer keeps its handle and
/// the download still completes; only the path is gone.
class _DeletesWhileWriting implements HttpClientAdapter {
  _DeletesWhileWriting(this.dir, this.bytes);

  final Directory dir;
  final List<int> bytes;

  @override
  Future<ResponseBody> fetch(RequestOptions options,
      Stream<List<int>>? requestStream, Future<void>? cancelFuture) async {
    final stream = Stream<Uint8List>.fromFutures(<Future<Uint8List>>[
      Future<Uint8List>.value(Uint8List.fromList(bytes.sublist(0, 4))),
      Future<Uint8List>(() async {
        // dio creates the destination only once these headers are in, so wait
        // for the file to appear before unlinking it.
        for (var i = 0; i < 500; i++) {
          final live = dir
              .listSync()
              .whereType<File>()
              .where((f) => f.path.contains(DioPdfDownloader.filePrefix))
              .toList();
          if (live.isNotEmpty) {
            for (final f in live) {
              f.deleteSync();
            }
            break;
          }
          await Future<void>.delayed(const Duration(milliseconds: 1));
        }
        return Uint8List.fromList(bytes.sublist(4));
      }),
    ]);
    return ResponseBody(stream, 200, headers: {
      Headers.contentTypeHeader: const ['application/pdf'],
      Headers.contentLengthHeader: <String>['${bytes.length}'],
    });
  }

  @override
  void close({bool force = false}) {}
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
