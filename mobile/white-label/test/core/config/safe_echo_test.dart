import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/safe_echo.dart';

/// Text that came from an input document (a key, a file name, an id) may be put
/// into a message only through [safeEcho]: capped, free of control characters
/// and with secret-shaped fragments replaced (second review 43).
void main() {
  // Assembled at run time: no key-shaped literal in this file.
  String b64url(String t) =>
      base64Url.encode(utf8.encode(t)).replaceAll('=', '');
  final jwt = 'ey${'J'}${b64url('{"alg":"HS256"}').substring(3)}.'
      '${b64url('{"sub":"zephyr-mart"}')}.${b64url('signature')}';
  final github = ['gh', 'p_', 'aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789'].join();
  final aws = ['AK', 'IA', 'IOSFODNN7', 'EXAMPLE'].join();
  final blob =
      base64.encode(List<int>.generate(300, (i) => (i * 37 + 11) & 0xff));

  group('ordinary text', () {
    test('short text, including Arabic, is unchanged', () {
      for (final s in [
        '',
        'unknown_field',
        'links.deep_link_hosts[1]',
        'متجر الأمل',
        'a' * 60,
      ]) {
        expect(safeEcho(s), s);
      }
    });

    test('anything that is not a string is shown by its text', () {
      expect(safeEcho(42), '42');
      expect(safeEcho(null), 'null');
    });
  });

  group('the cap', () {
    test('text over 60 characters is cut to 59 and an ellipsis', () {
      final out = safeEcho('b' * 61);
      expect(out, '${'b' * 59}…');
      expect(out.length, 60);
    });

    test('the limit is a parameter', () {
      expect(safeEcho('c' * 30, max: 10), '${'c' * 9}…');
    });

    test('a pair of UTF-16 units is never split', () {
      final out = safeEcho('${'d' * 58}😀😀😀');
      expect(out.runes.length, lessThanOrEqualTo(60));
      expect(() => utf8.encode(out), returnsNormally);
      expect(
          out.codeUnits.where((u) => u >= 0xD800 && u <= 0xDFFF).length % 2, 0);
    });

    test('no input makes the output longer than the limit', () {
      for (final s in [
        'x' * 1000000,
        '\n' * 5000,
        'ع' * 70,
        '😀' * 100,
        '<redacted>' * 50,
        blob,
        jwt * 20,
      ]) {
        expect(safeEcho(s).runes.length, lessThanOrEqualTo(60));
      }
    });
  });

  group('control characters', () {
    test('a line break, a tab or an escape cannot forge a log line', () {
      final out = safeEcho('a\nERROR forged\r\n\t\u001b[31m\u0000z y');
      expect(out, isNot(contains('\n')));
      expect(out, isNot(contains('\r')));
      expect(out, isNot(contains('\u001b')));
      expect(out, isNot(contains('\u0000')));
      expect(out, isNot(contains(' ')));
      expect(out, contains('forged'));
    });
  });

  group('secret-shaped fragments', () {
    test('a token on its own is replaced as a whole', () {
      expect(safeEcho(jwt), '<redacted>');
      expect(safeEcho(github), '<redacted>');
      expect(safeEcho(aws), '<redacted>');
      expect(safeEcho(blob), '<redacted>');
    });

    test('only the secret-shaped word of a longer text is replaced', () {
      expect(safeEcho('the key $github is in logo.png'),
          'the key <redacted> is in logo.png');
      expect(safeEcho('$aws.png'), startsWith('<redacted>'));
      expect(safeEcho('$aws.png'), isNot(contains('IOSF')));
    });

    test('a file name made of a token is replaced', () {
      final out = safeEcho('$github.png');
      expect(out, isNot(contains('aBcD')));
      expect(out, contains('<redacted>'));
    });

    test('URL credentials, a PEM block and a wrapped block are replaced', () {
      expect(safeEcho('https://user:pass@host.test/x'), '<redacted>');
      expect(safeEcho('${'-' * 5}BEGIN PRIVATE KEY${'-' * 5}\nQUJD'),
          '<redacted>');
      final wrapped = [
        for (var i = 0; i < blob.length; i += 64)
          blob.substring(i, i + 64 > blob.length ? blob.length : i + 64)
      ].join('\n');
      expect(safeEcho(wrapped), '<redacted>');
    });

    test('no part of a secret survives a cut in the middle of it', () {
      // The secret starts before the cut and runs past it: a prefix of it must
      // not be echoed.
      final text = '${'f' * 40} ${'QUJD' * 30}';
      final out = safeEcho(text);
      expect(out, isNot(contains('QUJD')));
      expect(out.runes.length, lessThanOrEqualTo(60));
    });

    test('a look-alike that is not a secret is kept', () {
      expect(safeEcho('ghost_town.png'), 'ghost_town.png');
      expect(safeEcho('sk_ prefix'), 'sk_ prefix');
    });
  });
}
