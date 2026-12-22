import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/features/product_details/widgets/pdf_preview_flutter.dart';

/// Session 11, Task C. The Syncfusion viewer is the **default** engine
/// (D-021/D-039), and it was the only one of the three with no failure state.
///
/// `SfPdfViewer` guards every failure branch of its loader with
/// `if (widget.onDocumentLoadFailed != null)`, and our call site wired no
/// callbacks at all, so a document that could not be fetched or parsed only
/// set the viewer's private `_hasError`. Its build then renders
/// `_getEmptyContainer()` — a bare `Container` coloured from the theme, which
/// with our white `SfPdfViewerThemeData` is a blank white rectangle with no
/// text, no reason and no way to try again. The other two engines both show a
/// message and a retry button; this one showed nothing.
///
/// `flutter_test` answers every HTTP request with an empty 400, so pumping the
/// widget exercises the real failure path without touching a network
/// (CLAUDE.md: no real side effects in tests).
void main() {
  Widget host(Widget child) => MaterialApp(
        home: Scaffold(body: child),
      );

  testWidgets('a document that cannot be loaded says so, and offers a retry',
      (tester) async {
    await tester.pumpWidget(host(const SyncfusionPdfPreview(
      url: 'https://cdn.invalid/does-not-load.pdf',
      fileName: 'invoice.pdf',
    )));

    // The loader is asynchronous; give it the frames it needs to fail. The
    // viewer also arms a half-second timer of its own in
    // didChangeDependencies, so keep pumping past it rather than leaving it
    // pending at teardown.
    for (var i = 0; i < 30; i++) {
      await tester.pump(const Duration(milliseconds: 100));
    }

    expect(find.byKey(const Key('pdf_preview_retry')), findsOneWidget,
        reason: 'a failed load must offer the same way out as the other two '
            'engines; a blank white panel is not a failure state');
    expect(find.byKey(const Key('pdf_preview_error')), findsOneWidget,
        reason: 'and it must say what happened');
    // The file name stays on screen: the sheet keeps its header.
    expect(find.text('invoice.pdf'), findsOneWidget);
  });

  testWidgets('the sheet can still be closed while it is failing',
      (tester) async {
    await tester.pumpWidget(host(const SyncfusionPdfPreview(
      url: 'https://cdn.invalid/does-not-load.pdf',
      fileName: 'invoice.pdf',
    )));
    for (var i = 0; i < 30; i++) {
      await tester.pump(const Duration(milliseconds: 100));
    }
    expect(find.byIcon(Icons.close), findsOneWidget);
  });
}
