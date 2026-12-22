import 'dart:async';
import 'dart:io';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/features/product_details/widgets/native_pdf_preview.dart';
import 'package:syriapharmacy/features/product_details/widgets/pdf_preview_flutter.dart';

import '../../helpers/fake_network.dart';

/// OI-066: the default PDF engine fetches with `http.readBytes`.
///
/// Verified in the pinned package (`syncfusion_flutter_pdfviewer-32.2.9`,
/// `lib/src/common/pdf_source.dart`): `NetworkPDFSource.getBytes` is one line,
/// `http.readBytes(Uri.parse(_url), headers: _headers)`. No timeout, no size
/// cap, no cancellation. A host that accepts the connection and then stalls
/// leaves the progress bar turning for as long as the socket stays open, and
/// closing the sheet does not stop the transfer.
///
/// The same file shows what makes the fix small: the two constructors differ
/// only in a strategy object. `BytePDFSource.getBytes` returns bytes already
/// in hand, and both go on through the *same* `_source.getBytes(context)` ->
/// `_getPdfFile(_pdfBytes)` -> password dialog -> renderer path in
/// `pdfviewer.dart`. Text selection, the password dialog, hyperlinks, page
/// navigation and zoom are properties of the one widget, not of where its
/// bytes came from.
///
/// So the bounded path downloads with the same [DioPdfDownloader] the other
/// two engines use — 30 s connect, 60 s receive, a 50 MiB cap, a working
/// cancel, a magic-byte check and no credentials — and hands the bytes to
/// `SfPdfViewer.memory`. It is **opt-in** (`PDF_PREVIEW_BOUNDED`), because
/// equivalence of the rendering itself is a device observation (check 11a)
/// and the owner's rule is that the default moves only after that.
const _pdf = [0x25, 0x50, 0x44, 0x46, 0x2d, 0x31, 0x2e, 0x34, 0x0a];

/// A loader the widget tests drive by hand: a widget test's clock is fake, so
/// neither a real transfer nor a real file read can complete inside one. What
/// the real downloader does with a real socket and a real file is tested
/// below, in plain tests.
class _FakeLoader implements PdfBytesLoader {
  _FakeLoader(Future<Uint8List> Function(Uri uri, CancelToken? token) answer)
      : _answer = ((uri, token, _) => answer(uri, token));

  /// For the test that needs the progress callback the widget passed in.
  _FakeLoader.withProgress(this._answer);

  final Future<Uint8List> Function(
    Uri uri,
    CancelToken? token,
    void Function(int received, int total)? onProgress,
  ) _answer;
  int calls = 0;
  CancelToken? lastToken;

  @override
  Future<Uint8List> loadBytes(
    Uri uri, {
    void Function(int received, int total)? onProgress,
    CancelToken? cancelToken,
  }) {
    calls++;
    lastToken = cancelToken;
    return _answer(uri, cancelToken, onProgress);
  }
}

void main() {
  late Directory temp;

  setUp(() {
    temp = Directory.systemTemp.createTempSync('sf_bounded_');
  });
  tearDown(() {
    if (temp.existsSync()) temp.deleteSync(recursive: true);
  });

  DioPdfDownloader real(FakeNetwork net, {int maxBytes = 1024 * 1024}) =>
      DioPdfDownloader(
        dio: Dio(BaseOptions(baseUrl: 'https://cdn.test'))
          ..httpClientAdapter = net,
        tempDir: () async => temp,
        maxBytes: maxBytes,
      );

  List<String> leftOverFiles() => temp
      .listSync()
      .map((e) => e.path.split('/').last)
      .where((n) => n.startsWith('pdf_preview_'))
      .toList();

  Uint8List? served;
  late List<SyncfusionMemorySession> sessions;

  setUp(() {
    served = null;
    sessions = <SyncfusionMemorySession>[];
  });

  Widget fakeViewer(BuildContext context, SyncfusionMemorySession session) {
    served = session.bytes;
    sessions.add(session);
    return const Text('viewer');
  }

  Widget host(Widget child) => MaterialApp(home: Scaffold(body: child));

  Widget preview(PdfBytesLoader loader,
          {bool bounded = true, String url = 'https://cdn.test/a.pdf'}) =>
      host(SyncfusionPdfPreview(
        url: url,
        fileName: 'a.pdf',
        bounded: bounded,
        loader: loader,
        memoryViewBuilder: fakeViewer,
      ));

  group('the default is untouched', () {
    test('bounded loading is off unless a build asks for it', () {
      expect(BuildDefines.pdfPreviewBounded, isFalse,
          reason: 'flipping this is an owner decision after device check 11a');
    });

    testWidgets('the unbounded viewer downloads nothing itself',
        (tester) async {
      final d = _FakeLoader((_, __) async => Uint8List.fromList(_pdf));
      await tester.pumpWidget(preview(d, bounded: false));
      // The real viewer arms a 500 ms timer in didChangeDependencies; pump
      // past it rather than leaving it pending (flutter_test answers every
      // HTTP request with an empty 400, so it gets no document).
      for (var i = 0; i < 8; i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }
      expect(d.calls, 0,
          reason: 'the package does its own fetching in this mode');
      expect(served, isNull);
    });
  });

  group('the bounded path', () {
    testWidgets('a small document reaches the viewer as bytes', (tester) async {
      final gate = Completer<Uint8List>();
      final d = _FakeLoader((_, __) => gate.future);
      await tester.pumpWidget(preview(d));
      expect(find.byType(CircularProgressIndicator), findsOneWidget);
      expect(served, isNull);

      gate.complete(Uint8List.fromList(_pdf));
      await tester.pumpAndSettle();

      expect(served, Uint8List.fromList(_pdf));
      expect(find.text('viewer'), findsOneWidget);
      expect(find.byType(CircularProgressIndicator), findsNothing);
    });

    testWidgets('a document over the cap says so, with a retry',
        (tester) async {
      final d = _FakeLoader((_, __) async =>
          throw const PdfPreviewException(PdfPreviewFailure.tooLarge));
      await tester.pumpWidget(preview(d));
      await tester.pumpAndSettle();

      expect(find.text('pdf_preview_too_large'), findsOneWidget);
      expect(find.byKey(const Key('pdf_preview_retry')), findsOneWidget);
    });

    testWidgets('a transfer that failed says so, with a retry', (tester) async {
      final d = _FakeLoader((_, __) async =>
          throw const PdfPreviewException(PdfPreviewFailure.network));
      await tester.pumpWidget(preview(d));
      await tester.pumpAndSettle();
      expect(find.text('pdf_preview_network'), findsOneWidget);
    });

    testWidgets('something that is not a PDF is refused', (tester) async {
      final d = _FakeLoader((_, __) async =>
          throw const PdfPreviewException(PdfPreviewFailure.notPdf));
      await tester.pumpWidget(preview(d));
      await tester.pumpAndSettle();
      expect(find.text('pdf_preview_failed'), findsOneWidget);
    });

    testWidgets('a failure retries and fetches again', (tester) async {
      var attempt = 0;
      final d = _FakeLoader((_, __) async {
        attempt++;
        if (attempt == 1) {
          throw const PdfPreviewException(PdfPreviewFailure.network);
        }
        return Uint8List.fromList(_pdf);
      });
      await tester.pumpWidget(preview(d));
      await tester.pumpAndSettle();
      expect(find.text('pdf_preview_network'), findsOneWidget);

      await tester.tap(find.byKey(const Key('pdf_preview_retry')));
      await tester.pumpAndSettle();

      expect(find.text('viewer'), findsOneWidget);
      expect(d.calls, 2, reason: 'retry must fetch again');
    });

    testWidgets('a document the viewer cannot open shows the error state',
        (tester) async {
      // Syncfusion reports one failure for the whole document
      // (`onDocumentLoadFailed`); unlike AndroidPdfViewer it has no per-page
      // error, so there is no page-level case to preserve here.
      final d = _FakeLoader((_, __) async => Uint8List.fromList(_pdf));
      await tester.pumpWidget(preview(d));
      await tester.pumpAndSettle();
      expect(sessions, hasLength(1));

      sessions.single.onFailed();
      await tester.pumpAndSettle();
      expect(find.text('pdf_preview_failed'), findsOneWidget);
      expect(find.byKey(const Key('pdf_preview_retry')), findsOneWidget);
    });

    testWidgets('closing the sheet cancels the transfer', (tester) async {
      // The whole point of OI-066: the package offers no way to stop its
      // fetch, so closing the preview left the socket running.
      final gate = Completer<Uint8List>();
      final d = _FakeLoader((_, __) => gate.future);
      await tester.pumpWidget(preview(d));
      await tester.pump();
      expect(d.lastToken, isNotNull);
      expect(d.lastToken!.isCancelled, isFalse);

      await tester.pumpWidget(host(const SizedBox()));
      expect(d.lastToken!.isCancelled, isTrue);

      // A transfer that lands anyway must reach nobody.
      gate.complete(Uint8List.fromList(_pdf));
      await tester.pumpAndSettle();
      expect(served, isNull, reason: 'nothing may be handed to a dead widget');
      expect(tester.takeException(), isNull,
          reason: 'a late completion must not setState after dispose');
    });

    testWidgets('the viewer keeps one byte list across rebuilds',
        (tester) async {
      // `BytePDFSource` declares no `operator ==`, so the package compares the
      // rebuilt source by identity, finds it different and then compares the
      // byte lists element by element. Equal bytes mean the document is not
      // reloaded — page, zoom and scroll survive — but handing it a fresh
      // list each rebuild would pay that compare every time, on up to 50 MiB.
      // (syncfusion_flutter_pdfviewer-32.2.9, pdfviewer.dart:1494-1511.)
      final d = _FakeLoader((_, __) async => Uint8List.fromList(_pdf));
      await tester.pumpWidget(preview(d));
      await tester.pumpAndSettle();
      expect(sessions, hasLength(1));

      // Same widget configuration: the State survives and build() runs again.
      await tester.pumpWidget(preview(d));
      await tester.pumpAndSettle();

      expect(sessions.length, greaterThan(1), reason: 'it must have rebuilt');
      expect(identical(sessions.first.bytes, sessions.last.bytes), isTrue,
          reason: 'one instance for the life of the preview');
      expect(d.calls, 1, reason: 'a rebuild must not fetch again');
    });

    testWidgets('progress is reported while the document arrives',
        (tester) async {
      // The package's own network path shows a progress bar with no value in
      // it, because `http.readBytes` cannot report one. The bounded path can.
      final gate = Completer<Uint8List>();
      void Function(int, int)? report;
      final d = _FakeLoader.withProgress((_, __, onProgress) {
        report = onProgress;
        return gate.future;
      });
      await tester.pumpWidget(preview(d));
      await tester.pump();

      double? valueOf() => tester
          .widget<CircularProgressIndicator>(
              find.byType(CircularProgressIndicator))
          .value;
      expect(valueOf(), isNull, reason: 'nothing is known yet');

      report!(512, 1024);
      await tester.pump();
      expect(valueOf(), closeTo(0.5, 0.001));

      gate.complete(Uint8List.fromList(_pdf));
      await tester.pumpAndSettle();
      expect(find.text('viewer'), findsOneWidget);
    });

    testWidgets('two previews in a row both work', (tester) async {
      final d = _FakeLoader((_, __) async => Uint8List.fromList(_pdf));
      await tester.pumpWidget(preview(d));
      await tester.pumpAndSettle();
      expect(find.text('viewer'), findsOneWidget);

      await tester.pumpWidget(host(const SizedBox()));
      await tester.pumpAndSettle();
      served = null;

      await tester.pumpWidget(preview(d));
      await tester.pumpAndSettle();
      expect(served, Uint8List.fromList(_pdf),
          reason: "the first preview's cleanup must not break the second");
      expect(d.calls, 2);
    });
  });

  group('the bounds themselves', () {
    test('both timeouts, and a size cap', () {
      final options = DioPdfDownloader.defaultOptions;
      expect(options.connectTimeout, const Duration(seconds: 30));
      expect(options.receiveTimeout, const Duration(seconds: 60));
      expect(DioPdfDownloader().maxBytes, 50 * 1024 * 1024);
    });

    test('a connect timeout is a failure, not a hang', () async {
      final net = FakeNetwork()
        ..failWith('/a.pdf', DioExceptionType.connectionTimeout);
      await expectLater(
        real(net).download(Uri.parse('https://cdn.test/a.pdf')),
        throwsA(isA<PdfPreviewException>()
            .having((e) => e.failure, 'failure', PdfPreviewFailure.network)),
      );
      expect(leftOverFiles(), isEmpty);
    });

    test('a receive timeout is a failure, not a hang', () async {
      final net = FakeNetwork()
        ..failWith('/a.pdf', DioExceptionType.receiveTimeout);
      await expectLater(
        real(net).download(Uri.parse('https://cdn.test/a.pdf')),
        throwsA(isA<PdfPreviewException>()
            .having((e) => e.failure, 'failure', PdfPreviewFailure.network)),
      );
      expect(leftOverFiles(), isEmpty);
    });

    test('a host that stalls is cut off by the cancel token', () async {
      final net = FakeNetwork()
        ..replyBytes('/slow.pdf', _pdf)
        ..holdPaths.add('/slow.pdf');
      final token = CancelToken();
      final pending = real(net)
          .download(Uri.parse('https://cdn.test/slow.pdf'), cancelToken: token);
      token.cancel('closed');
      await expectLater(
        pending,
        throwsA(isA<PdfPreviewException>()
            .having((e) => e.failure, 'failure', PdfPreviewFailure.cancelled)),
      );
      net.release();
      expect(leftOverFiles(), isEmpty,
          reason: 'a cancelled transfer leaves no half-written document');
    });

    test('the bytes arrive and nothing is left on disk', () async {
      final net = FakeNetwork()..replyBytes('/a.pdf', _pdf);
      final bytes =
          await real(net).loadBytes(Uri.parse('https://cdn.test/a.pdf'));
      expect(bytes, Uint8List.fromList(_pdf));
      expect(leftOverFiles(), isEmpty,
          reason: 'a preview document left in the cache directory is one more '
              "copy of somebody's purchase on the device");
    });

    test('a document over the cap is refused and leaves nothing', () async {
      final net = FakeNetwork()
        ..replyBytes('/big.pdf', List<int>.filled(4096, 0x41));
      await expectLater(
        real(net, maxBytes: 512)
            .loadBytes(Uri.parse('https://cdn.test/big.pdf')),
        throwsA(isA<PdfPreviewException>()
            .having((e) => e.failure, 'failure', PdfPreviewFailure.tooLarge)),
      );
      expect(leftOverFiles(), isEmpty);
    });

    test('a sign-in page served at a .pdf URL is refused', () async {
      final net = FakeNetwork()
        ..reply('/a.pdf', json: null, body: '<html>sign in</html>');
      await expectLater(
        real(net).loadBytes(Uri.parse('https://cdn.test/a.pdf')),
        throwsA(isA<PdfPreviewException>()
            .having((e) => e.failure, 'failure', PdfPreviewFailure.notPdf)),
      );
      expect(leftOverFiles(), isEmpty);
    });

    test('no credential reaches the preview host', () async {
      final net = FakeNetwork()..replyBytes('/a.pdf', _pdf);
      await real(net).loadBytes(Uri.parse('https://cdn.test/a.pdf'));
      final headers = net
          .last('/a.pdf')
          .options
          .headers
          .keys
          .map((k) => k.toLowerCase())
          .toList();
      expect(headers, isNot(contains('authorization')));
      expect(headers, isNot(contains('cookie')));
    });
  });
}
