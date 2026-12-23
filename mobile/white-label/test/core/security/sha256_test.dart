import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

/// The hash behind the legacy-identity denylist and the export manifest. The
/// reference digests were produced with Python's hashlib; the lengths cover
/// the padding boundaries of a 64-byte block.
void main() {
  List<int> pattern(int n) => List<int>.generate(n, (i) => (i * 7 + 3) % 251);

  test('NIST vectors', () {
    expect(sha256Hex(const <int>[]),
        'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855');
    expect(sha256Hex(utf8.encode('abc')),
        'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
  });

  test('block-boundary lengths', () {
    const expected = <int, String>{
      1: '084fed08b978af4d7d196a7446a86b58009e636b611db16211b65a9aadff29c5',
      3: '6ab0dba1f4f1dfbb37b4f9eeb092c09fca4900ad32bdcd147d8dde35d6c87c35',
      55: '1deace58c745f3ecadde68a5923f494c3703fa73f0306483ccb898a5826e8d70',
      56: '06dbe23685750e4d3881ded95047abaf93fa8f9c5d3501dc57c717a72ff1398e',
      57: '011f4bced20a249afb834d24b3e4eca31ad5ea2bdd1d8a1a564c2d2410398e69',
      63: '47fb38b12335c9298d09280515c0666489a189d1554bb0ac1a0740806ce9d8b6',
      64: 'dfa798724b1a8014994f363e5da7474ed26ce3757fb29e07aa47ad5a9352d37b',
      65: 'dd2eab5a5507d7717c63ce953d9ac61752c21e664425ad1227054722a0d97f69',
      119: 'c6e0f435df5d7d265baacca31e0602c00aa22fa6d3819aed664649294c743756',
      120: '17eb8960823a644bde3065620bb9d45931fe8993fd8eb692a17aff0fd725db6a',
      1000: 'a9425c416f534025a4e2422bd14adba4ec3d4a68d10c3329be8df612964d2b6e',
    };
    expected.forEach((n, digest) {
      expect(sha256Hex(pattern(n)), digest, reason: 'length $n');
    });
  });

  test('a million bytes and non-ASCII text', () {
    expect(sha256Hex(List<int>.filled(1000000, 0x61)),
        'cdc76e5c9914fb9281a1c7e284d73e67f1809a48a497200e046d39ccc7112cd0');
    expect(sha256OfString('é-ك'),
        '95965a415e5910c231e829cac5f9f520770479fce6f3689c551b0a075ef1796b');
  });

  test('a Uint8List view and a plain list hash the same', () {
    final data = pattern(200);
    expect(sha256Hex(data), sha256Hex(data.sublist(0)));
  });

  group('sha256Prefix32 (the scanner\'s fast path)', () {
    int prefixOfHex(String text) =>
        int.parse(sha256OfString(text).substring(0, 8), radix: 16);

    test('equals the first eight hex digits for every length around the block',
        () {
      for (var n = 0; n <= 140; n++) {
        final ascii = String.fromCharCodes(
            List<int>.generate(n, (i) => 0x20 + (i * 7 + n) % 95));
        expect(sha256Prefix32(ascii), prefixOfHex(ascii), reason: 'length $n');
      }
    });

    test('equals the first eight hex digits for non-ASCII text', () {
      for (final text in [
        '\u00E9',
        '\u0645\u062A\u062C\u0631 \u0627\u0644\u0632\u0641\u064A\u0631',
        'caf\u00E9 ${'x' * 60}',
        'a\u{1F600}b',
        '\u00E9' * 27, // 54 UTF-16 units, 108 UTF-8 bytes
        '\u00E9' * 28,
        '\uFFFD',
      ]) {
        expect(sha256Prefix32(text), prefixOfHex(text), reason: text);
      }
    });

    test('known digests', () {
      // sha256("") = e3b0c442..., sha256("abc") = ba7816bf...
      expect(sha256Prefix32(''), 0xe3b0c442);
      expect(sha256Prefix32('abc'), 0xba7816bf);
    });

    test('a long call does not disturb the next short one (shared buffers)',
        () {
      final first = sha256Prefix32('abc');
      sha256Prefix32('x' * 500);
      sha256Prefix32('\u00E9' * 30);
      expect(sha256Prefix32('abc'), first);
      expect(sha256OfString('abc').startsWith('ba7816bf'), isTrue);
      sha256Prefix32('abc');
      expect(sha256Hex(utf8.encode('abc')),
          'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
    });
  });
}
