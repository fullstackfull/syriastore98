import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// OI-059: an entry's **id** must add nothing to what the file already shows.
///
/// The committed denylist publishes, per entry, a SHA-256, a length and a
/// four-character `mask` — deliberately, so a scanner report can name a finding
/// without naming the value. The id is the other published field, and the
/// builder's give-away check (OI-056) refuses an id that spells its value out.
/// Six `template_vendor` entries were written before that check existed and
/// still carried ids that spell the vendor name, which is why the committed
/// file could not be rebuilt by its own builder.
///
/// This test does not need the private values to catch that. The mask is the
/// value's first four characters, and it is already public — so an id that
/// contains the mask's characters is, by construction, repeating part of the
/// value. That is checkable from the committed file alone, deterministically,
/// and it never prints a value: on failure it names the entry's id only.
void main() {
  final denylist = jsonDecode(
      File('tool/merchant_generator/legacy_identity_denylist.json')
          .readAsStringSync()) as Map<String, Object?>;
  final entries = (denylist['entries']! as List).cast<Map<String, Object?>>();

  /// Lower-cased, letters and digits only: `brand_6valley` -> `brand6valley`.
  String squash(String s) =>
      s.toLowerCase().replaceAll(RegExp(r'[^a-z0-9؀-ۿ]'), '');

  /// The mask without its trailing ellipsis.
  String visible(Map<String, Object?> e) =>
      (e['mask']! as String).replaceAll('…', '').replaceAll('...', '');

  test('the file is shaped as expected before anything is asserted about it',
      () {
    expect(entries, isNotEmpty);
    for (final e in entries) {
      expect(e['id'], isA<String>());
      expect(e['mask'], isA<String>());
      expect(e['hash'], isA<String>());
    }
  });

  test('no id repeats any of its own published mask', () {
    final offenders = <String>[];
    for (final e in entries) {
      final id = squash(e['id']! as String);
      final mask = squash(visible(e));
      if (mask.isEmpty) continue;
      // Both directions: the id containing the mask is the real case, and the
      // mask containing the id is checked because it would be just as much of
      // a give-away if an id were ever shortened to three characters.
      if (id.contains(mask) || (id.isNotEmpty && mask.contains(id))) {
        offenders.add(e['id']! as String);
      }
    }
    expect(offenders, isEmpty,
        reason: 'these ids repeat part of the value they hash, so the builder '
            'refuses them and the committed file cannot be rebuilt (OI-059): '
            '${offenders.join(', ')}');
  });

  test('no id repeats ANOTHER entry\'s mask either', () {
    // A vendor name spelled in one entry's id is just as readable when the
    // value sits in a different entry — the four language variants of one
    // brand were exactly that shape.
    final masks = <String, String>{
      for (final e in entries) e['id']! as String: squash(visible(e)),
    };
    final offenders = <String>[];
    for (final e in entries) {
      final id = squash(e['id']! as String);
      for (final other in masks.entries) {
        if (other.key == e['id']) continue;
        if (other.value.length >= 3 && id.contains(other.value)) {
          offenders.add('${e['id']} ~ ${other.key}');
        }
      }
    }
    expect(offenders, isEmpty,
        reason: 'an id must not read as another entry\'s value: '
            '${offenders.join(', ')}');
  });

  test('ids stay unique, stable-looking and free of spaces', () {
    final ids = entries.map((e) => e['id']! as String).toList();
    expect(ids.toSet().length, ids.length, reason: 'duplicate id');
    for (final id in ids) {
      expect(id, matches(RegExp(r'^[a-z0-9_]+$')),
          reason: '$id is not a plain lower-case identifier');
      expect(id.length, greaterThanOrEqualTo(5),
          reason: '$id is short enough to collide with a mask by chance');
    }
  });
}
