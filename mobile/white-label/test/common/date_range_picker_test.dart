import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/common/basewidget/date_range_picker.dart';

/// A page with one button that opens [pickDateRange] and stores the answer.
Widget _app({
  required void Function(DateRange?) onResult,
  DateTime? initialStart,
  DateTime? initialEnd,
  Locale? locale,
}) {
  return MaterialApp(
    locale: locale,
    localizationsDelegates: GlobalMaterialLocalizations.delegates,
    supportedLocales: const [Locale('en'), Locale('ar')],
    home: Builder(
      builder: (context) => Scaffold(
        body: Center(
          child: ElevatedButton(
            onPressed: () async => onResult(await pickDateRange(context,
                initialStart: initialStart, initialEnd: initialEnd)),
            child: const Text('open'),
          ),
        ),
      ),
    ),
  );
}

Future<void> _tapDay(WidgetTester tester, int day) async {
  final l10n = MaterialLocalizations.of(
      tester.element(find.byType(DateRangePickerDialog)));
  await tester.tap(find
      .descendant(
          of: find.byType(DateRangePickerDialog),
          matching: find.text(l10n.formatDecimal(day)))
      .first);
  await tester.pump();
}

void main() {
  setUp(() {});

  testWidgets('picks a start and an end date and returns them', (tester) async {
    DateRange? result;
    await tester.pumpWidget(_app(
      onResult: (r) => result = r,
      initialStart: DateTime(2025, 3, 3),
      initialEnd: DateTime(2025, 3, 4),
    ));
    await tester.tap(find.text('open'));
    await tester.pumpAndSettle();

    await _tapDay(tester, 10);
    await _tapDay(tester, 15);
    await tester.tap(find.text('Save'));
    await tester.pumpAndSettle();

    expect(result, isNotNull);
    expect(result!.startDate, DateTime(2025, 3, 10));
    expect(result!.endDate, DateTime(2025, 3, 15));
  });

  testWidgets('cancelling returns null and changes nothing', (tester) async {
    DateRange? result = const DateRange(null, null);
    await tester.pumpWidget(_app(onResult: (r) => result = r));
    await tester.tap(find.text('open'));
    await tester.pumpAndSettle();
    await tester.tap(find.byTooltip('Close'));
    await tester.pumpAndSettle();
    expect(result, isNull);
  });

  testWidgets(
      'an unusable initial range never throws (partial, reversed, out of bounds)',
      (tester) async {
    for (final (start, end) in <(DateTime?, DateTime?)>[
      (DateTime(2025, 3, 3), null), // only a start, as the old picker allowed
      (null, DateTime(2025, 3, 3)),
      (DateTime(2025, 3, 9), DateTime(2025, 3, 2)), // reversed
      (DateTime(1980, 1, 1), DateTime(1980, 1, 5)), // before the allowed window
      (DateTime(2200, 1, 1), DateTime(2200, 1, 5)), // after it
    ]) {
      await tester.pumpWidget(
          _app(onResult: (_) {}, initialStart: start, initialEnd: end));
      await tester.tap(find.text('open'));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull, reason: '$start .. $end');
      expect(find.byType(DateRangePickerDialog), findsOneWidget);
      await tester.tap(find.byTooltip('Close'));
      await tester.pumpAndSettle();
    }
  });

  testWidgets('works in Arabic (right-to-left, localised digits)',
      (tester) async {
    DateRange? result;
    await tester.pumpWidget(_app(
      locale: const Locale('ar'),
      onResult: (r) => result = r,
      initialStart: DateTime(2025, 3, 3),
      initialEnd: DateTime(2025, 3, 4),
    ));
    await tester.tap(find.text('open'));
    await tester.pumpAndSettle();
    expect(
        Directionality.of(tester.element(find.byType(DateRangePickerDialog))),
        TextDirection.rtl);

    await _tapDay(tester, 12);
    await _tapDay(tester, 20);
    final l10n = MaterialLocalizations.of(
        tester.element(find.byType(DateRangePickerDialog)));
    await tester.tap(find.text(l10n.saveButtonLabel));
    await tester.pumpAndSettle();

    expect(result!.startDate, DateTime(2025, 3, 12));
    expect(result!.endDate, DateTime(2025, 3, 20));
  });

  test('DateRange is a plain value', () {
    expect(const DateRange(null, null).startDate, isNull);
    final a = DateRange(DateTime(2025, 1, 1), DateTime(2025, 1, 2));
    expect(a.startDate, DateTime(2025, 1, 1));
    expect(a.endDate, DateTime(2025, 1, 2));
  });
}
