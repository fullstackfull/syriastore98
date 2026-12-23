import 'package:flutter/material.dart';

/// A chosen date range. Either end may be null (nothing chosen yet), which is
/// how the wallet and loyalty filters have always stored it.
class DateRange {
  const DateRange(this.startDate, this.endDate);

  final DateTime? startDate;
  final DateTime? endDate;
}

/// Lets the shopper choose a start and an end date, for the wallet and loyalty
/// transaction filters.
///
/// This is Flutter's own range picker (BSD-licensed, part of the SDK), so it
/// carries no per-merchant licence cost, follows the app theme and the
/// right-to-left layout, uses the app's Material localisations (month names,
/// Arabic digits) and ships with the SDK's accessibility semantics. It
/// replaces `SfDateRangePicker` (Syncfusion), see D-021 / LIC-2.
///
/// Returns `null` when the shopper cancels. A range is only returned complete:
/// the SDK picker has no "start only" state (a single day is start == end).
/// [initialStart] / [initialEnd] are used only when both are present and fit
/// the allowed window; anything else opens the picker empty instead of
/// throwing.
Future<DateRange?> pickDateRange(
  BuildContext context, {
  DateTime? initialStart,
  DateTime? initialEnd,
}) async {
  final first = DateTime(2000);
  final last = DateTime(2100, 12, 31);

  DateTimeRange? initial;
  if (initialStart != null &&
      initialEnd != null &&
      !initialStart.isAfter(initialEnd) &&
      !initialStart.isBefore(first) &&
      !initialEnd.isAfter(last)) {
    initial = DateTimeRange(start: initialStart, end: initialEnd);
  }

  final picked = await showDateRangePicker(
    context: context,
    firstDate: first,
    lastDate: last,
    initialDateRange: initial,
    currentDate: DateTime.now(),
    initialEntryMode: DatePickerEntryMode.calendarOnly,
  );
  if (picked == null) return null;
  return DateRange(picked.start, picked.end);
}
