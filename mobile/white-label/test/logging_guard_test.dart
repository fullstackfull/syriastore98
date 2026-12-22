import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// `.claude/rules/security.md`: *"Do not log tokens, passwords, OTPs, phone
/// numbers, e-mails, raw request bodies or raw API responses. The `kDebugMode`
/// guard is not a licence: debug APKs circulate and `adb logcat` is
/// world-readable."*
///
/// `debugPrint` is not stripped from a release build — it forwards to `print`
/// through `debugPrintThrottled` — so a leftover trace of a decoded API
/// response ships to every device and lands in `logcat`, where any app with
/// `READ_LOGS`, and any USB-connected machine, can read it.
///
/// This guard is deliberately narrow: it looks for a logging call whose text
/// interpolates an object named like a server answer. That is the shape of the
/// mistake that actually happened (a seller list printed in full), not an
/// attempt to judge every string in the app.
void main() {
  final logCallWithResponse = RegExp(
      r'''\b(?:debugPrint|print|log)\(\s*['"][^'"]*\$\{?(?:response|apiResponse|decoded|responseBody|body)\b''');
  final guard = RegExp(r'kDebugMode|verboseLogging');

  late List<String> sites;

  setUpAll(() {
    sites = <String>[];
    for (final file in Directory('lib')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart'))) {
      final lines = file.readAsLinesSync();
      for (var i = 0; i < lines.length; i++) {
        final line = lines[i];
        if (line.trimLeft().startsWith('//')) continue;
        if (!logCallWithResponse.hasMatch(line)) continue;
        // The guard may be on this line (`if (kDebugMode) debugPrint(...)`) or
        // open an enclosing block just above it.
        final window = lines.sublist(i > 2 ? i - 2 : 0, i + 1).join('\n');
        if (!guard.hasMatch(window)) {
          sites.add('${file.path}:${i + 1}: ${line.trim()}');
        }
      }
    }
  });

  test('the scan still finds logging calls at all', () {
    // Without this, a change to the regex (or to Dart's logging names) would
    // turn the test below into a tautology that passes for the wrong reason.
    var matched = 0;
    for (final file in Directory('lib')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart'))) {
      for (final line in file.readAsLinesSync()) {
        if (logCallWithResponse.hasMatch(line)) matched++;
      }
    }
    expect(matched, greaterThanOrEqualTo(2),
        reason: 'the app does log diagnostics about responses; a scan that '
            'finds none is measuring nothing');
  });

  test('no server answer is logged outside a debug guard', () {
    expect(sites, isEmpty,
        reason: 'these log a server answer into a release build, where it '
            'reaches logcat:\n  ${sites.join('\n  ')}');
  });

  /// D-013 — *remove credential/PII logging even when `kDebugMode`-guarded.*
  ///
  /// Two separate rules, because `print` and PII are separate problems.
  List<String> scan(bool Function(List<String> lines, int i) offends) {
    final found = <String>[];
    for (final file in Directory('lib')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart'))) {
      final lines = file.readAsLinesSync();
      for (var i = 0; i < lines.length; i++) {
        if (lines[i].trimLeft().startsWith('//')) continue;
        if (offends(lines, i)) found.add('${file.path}:${i + 1}');
      }
    }
    return found;
  }

  test('nothing calls print without a debug guard', () {
    // `print` is not `debugPrint`: it writes in every build, so an unguarded
    // one ships. Seven of these were still in the tree, and one of them
    // printed every order id and price of the signed-in customer.
    final bare = RegExp(r'(?<![.\w])print\(');
    final offenders = scan((lines, i) {
      if (!bare.hasMatch(lines[i])) return false;
      final window = lines.sublist(i > 3 ? i - 3 : 0, i + 1).join('\n');
      return !guard.hasMatch(window);
    });
    expect(offenders, isEmpty,
        reason: 'these print in a release build:\n  ${offenders.join('\n  ')}');
  });

  test('a push notification\'s own content is never logged', () {
    // The payload carries whatever the backend sent this customer: an order
    // number, a name, the text of a chat message. `message.data` logged
    // wholesale is the worst of it. A debug guard does not make that
    // acceptable (D-013), and debug APKs circulate.
    // The forbidden thing is the *content*: a title, a body, a loc key, the
    // whole data map, or one value out of it. The *shape* — whether a
    // notification came, how many keys the payload had — carries nothing
    // about the customer and is what makes a push debuggable at all, so it
    // stays allowed.
    final payload = RegExp(
        r'''\b(?:debugPrint|print)\([^;]*(?:message\.notification[!?]?\.(?:title|body|titleLocKey)|\$\{message\.data\}|message\.data\[)''');
    final offenders = scan((lines, i) {
      final window = lines
          .sublist(i, i + 2 > lines.length ? lines.length : i + 2)
          .join('\n');
      return payload.hasMatch(window) && !lines[i].trimLeft().startsWith('//');
    });
    expect(offenders, isEmpty,
        reason: 'these log a push payload:\n  ${offenders.join('\n  ')}');
  });
}
