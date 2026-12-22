@Timeout(Duration(minutes: 10))
library;

import 'dart:math';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

/// The scanner reads whole repositories, so its running time must be linear in
/// the text and must not depend on how a hostile or merely odd file is shaped.
/// The shapes are the ones that made earlier versions quadratic or cubic: a
/// token of many dot-separated labels, one very long line, a binary file.
///
/// ## How the time is judged
///
/// A wall clock on a shared machine is noisy, so no test compares a time with
/// a small absolute number. What is asserted is a *ratio*, measured in this
/// process: the same shape at a size and at eight times that size. A linear
/// scanner takes about eight times as long, a quadratic one sixty-four times;
/// the limit (three times linear) sits in between with room on both sides.
/// Each time is the smallest of several samples (a busy machine can only make
/// a sample slower, never faster), a sample repeats the scan until it has run
/// for a while, and a ratio that is too high is measured again twice before
/// the test fails.
///
/// The absolute ceiling (ten seconds) exists only so that a scan that never
/// ends is reported instead of waiting for the CI timeout; it is far above what
/// the work needs on a loaded machine.
///
/// All ratios are measured once, first (the guard cases, on sizes a cubic
/// scanner can still finish, come before the others), and the measuring stops
/// at the first case that fails. Every test with a big input then fails at
/// once instead of running: a scanner that is not linear would need hours.
void main() {
  // A list whose entries have EVERY length from 1 to 80, so that the cheap
  // length filter lets every candidate through to the hash: the worst case.
  final worstEntries = <DenylistEntry>[
    for (var n = 1; n <= 80; n++)
      DenylistEntry(
        id: 'e$n',
        category: 'c',
        scope: 'hard',
        hash: sha256OfString('entry number $n that never occurs in text'),
        length: n,
        mask: 'e…',
      ),
    // plus a real, findable one
    DenylistEntry.fromPlain('brand', 'brand_name', 'hard', 'oldshop'),
  ];
  final worst = LegacyIdentityDenylist(worstEntries);

  // The distinct lengths of the real denylist when this test was written
  // (27 values between 6 and 72), with random hashes: a list of the size and
  // shape the tools really use.
  const realLengths = <int>[
    6, 7, 9, 10, 11, 12, 13, 14, 15, 17, 18, 19, 20, 21, 22, 24, 25, 26, //
    31, 32, 39, 40, 41, 44, 45, 71, 72,
  ];
  final realisticEntries = <DenylistEntry>[
    for (final n in realLengths)
      DenylistEntry(
        id: 'r$n',
        category: 'c',
        scope: 'hard',
        hash: sha256OfString('another entry number $n, never in text'),
        length: n,
        mask: 'r…',
      ),
    DenylistEntry.fromPlain('brand', 'brand_name', 'hard', 'oldshop'),
  ];
  final realistic = LegacyIdentityDenylist(realisticEntries);

  // ---- measuring -----------------------------------------------------------

  /// Only a scan that never ends is caught by this; see the class comment.
  const hangGuard = Duration(seconds: 10);

  /// The size step of a ratio test, and how many times slower than linear the
  /// bigger input may be before the test fails (a quadratic scanner is
  /// `factor` times slower than linear, a cubic one `factor` squared).
  const factor = 8;
  const slack = 3;

  /// Microseconds one scan of [text] takes: the smallest of [samples]
  /// samples. A sample runs the scan, on a list that has not seen any text
  /// (the list remembers candidates it has already rejected), until at least
  /// 20 ms have passed and averages them, so that a scan of a few
  /// microseconds is measured over thousands of runs. Taking samples stops
  /// after about four seconds, which only a slow scan reaches.
  double scanMicros(List<DenylistEntry> entries, String text,
      {int samples = 5}) {
    const window = 20000;
    const budget = 4000000;
    var best = double.infinity;
    var spent = 0;
    for (var s = 0; s < samples && spent < budget; s++) {
      var elapsed = 0;
      var runs = 0;
      while (elapsed < window) {
        final list = LegacyIdentityDenylist(entries);
        final sw = Stopwatch()..start();
        list.scanText(text);
        elapsed += sw.elapsedMicroseconds;
        runs++;
      }
      spent += elapsed;
      best = min(best, elapsed / runs);
    }
    return best;
  }

  /// The ratio of the time of `build(small * factor)` to that of
  /// `build(small)`, the best of three attempts. The small size is measured
  /// before and after the big one, so that the first measurement of a process
  /// (the code is still being compiled) cannot make the small size look slow.
  double scalingRatio(
      List<DenylistEntry> entries, String Function(int) build, int small) {
    final smallText = build(small);
    final bigText = build(small * factor);
    var best = double.infinity;
    for (var attempt = 0; attempt < 3; attempt++) {
      final before = scanMicros(entries, smallText);
      final big = scanMicros(entries, bigText);
      final after = scanMicros(entries, smallText);
      best = min(best, big / min(before, after));
      if (best < factor * slack) break;
    }
    return best;
  }

  Duration time(void Function() body) {
    final sw = Stopwatch()..start();
    body();
    return sw.elapsed;
  }

  Set<String> ids(String text) => worst.scanText(text).map((h) => h.id).toSet();

  // ---- the scaling cases -------------------------------------------------------

  String repeated(String unit, int n) => List<String>.filled(n, unit).join();

  String randomPieces(int n) {
    const separators = ['-', '_', '.', '/', '@', ':'];
    final rng = Random(21);
    final b = StringBuffer();
    for (var i = 0; i < n; i++) {
      b.write(String.fromCharCodes(
          List<int>.generate(1 + rng.nextInt(5), (_) => 97 + rng.nextInt(26))));
      b.write(separators[rng.nextInt(separators.length)]);
    }
    return b.toString();
  }

  // Each case is a shape of text at two sizes. The guard cases come first and
  // use sizes a cubic scanner can still finish (75 and 600 pieces; the cubic
  // version needed 23 s for 1,600 labels).
  final guardCases = <String, String Function(int)>{
    'dotted labels': (n) => repeated('a.', n),
    'hyphenated pieces': (n) => repeated('ab-', n),
    'camelCase humps': (n) => repeated('Ab', n),
    'separated pieces': (n) => repeated('a:b@', n),
  };
  final shapeCases = <String, ({String Function(int) build, int small})>{
    for (final unit in [
      'ab.cd.',
      'ab-cd-',
      'ab_cd_',
      'abCd',
      'ab/cd/',
      'a.',
      'ab:cd@',
      'a-b:c@d.e/',
    ])
      'a single token of "$unit" repeated': (
        build: (n) => repeated(unit, n),
        small: 2500
      ),
    'a single token of random pieces and random separators': (
      build: randomPieces,
      small: 1500
    ),
    'many words on one line': (
      build: (n) => repeated('lorem ipsum dolor sit ', n),
      small: 2500
    ),
    // (a regular expression that looked for the run from every position of it
    // needed time quadratic in its length)
    'a long run of backslashes before an escape': (
      build: (n) => '\\u${'\\' * (n * 4)}x',
      small: 1000
    ),
    'a long numeric reference': (
      build: (n) => '&#x${'0' * (n * 4)}',
      small: 1000
    ),
    'a long decimal reference': (
      build: (n) => '&#${'0' * (n * 4)}1;',
      small: 1000
    ),
    'a long braced escape': (build: (n) => '\\u{${'0' * (n * 4)}', small: 1000),
    'a long \\U escape': (build: (n) => '\\U${'0' * (n * 4)}', small: 1000),
    'many numeric references': (build: (n) => '&#x0' * n, small: 1000),
    'many braced escapes': (build: (n) => '\\u{0' * n, small: 1000),
  };

  // All ratios are measured once, before any test, and a case that fails ends
  // the measuring: a scanner that is not linear would need hours for the big
  // inputs below, so those tests stop at once instead of waiting for it.
  final ratios = <String, double>{};
  String? broken;
  const limit = factor * slack;

  setUpAll(() {
    void measure(String name, List<DenylistEntry> entries,
        String Function(int) build, int small) {
      if (broken != null) return;
      final ratio = scalingRatio(entries, build, small);
      ratios[name] = ratio;
      if (ratio >= limit) broken = name;
    }

    guardCases.forEach((name, build) {
      measure('guard: $name', worstEntries, build, 75);
    });
    shapeCases.forEach((name, c) {
      measure(name, realisticEntries, c.build, c.small);
    });
  });

  /// Fails at once when a scaling case failed (see above).
  void requireScaling() {
    if (broken != null) {
      fail('skipped: the scaling case "$broken" failed; the case below may '
          'not terminate');
    }
  }

  void expectRatio(String name, {required String what}) {
    final ratio = ratios[name];
    if (ratio == null) {
      fail('not measured: the scaling case "$broken" failed first');
    }
    expect(ratio, lessThan(limit),
        reason: '$what took ${ratio.toStringAsFixed(1)} times as long '
            '(linear: about $factor, quadratic: ${factor * factor}, '
            'cubic: ${factor * factor * factor})');
  }

  group('quick scaling guard (no quadratic or cubic blow-up)', () {
    for (final name in guardCases.keys) {
      test('$name: $factor times the input takes about $factor times as long',
          () {
        expectRatio('guard: $name', what: '$factor times the input');
      });
    }
  });

  group('running time is linear in the size of the input', () {
    // Eight times the input must not take much more than eight times as long
    // (a quadratic scanner takes sixty-four times as long).
    for (final name in shapeCases.keys) {
      test(name, () {
        expectRatio(name, what: '$factor times the input');
      });
    }
  });

  // ---- a token of many pieces ------------------------------------------------

  group('a token of many dot-separated labels', () {
    test('20,000 labels', () {
      requireScaling();
      final text = List<String>.filled(20000, 'a').join('.');
      late List<LegacyIdentityHit> hits;
      final took = time(() => hits = worst.scanText(text));
      expect(took, lessThan(hangGuard));
      expect(hits, isEmpty);
    }, timeout: const Timeout(Duration(seconds: 120)));

    test('20,000 labels of mixed length, and a name at the end', () {
      requireScaling();
      final rng = Random(7);
      final labels = [
        for (var i = 0; i < 20000; i++)
          String.fromCharCodes(List<int>.generate(
              1 + rng.nextInt(6), (_) => 97 + rng.nextInt(26)))
      ];
      final text = '${labels.join('.')}.oldshop';
      late Set<String> found;
      final took = time(() => found = ids(text));
      expect(took, lessThan(hangGuard));
      expect(found, contains('brand'));
    }, timeout: const Timeout(Duration(seconds: 120)));

    test('20,000 labels with the other joiners', () {
      requireScaling();
      for (final joiner in ['-', '_', '/', ':', '@']) {
        final text = List<String>.filled(20000, 'ab').join(joiner);
        final took = time(() => worst.scanText(text));
        expect(took, lessThan(hangGuard), reason: 'joiner $joiner');
      }
    }, timeout: const Timeout(Duration(seconds: 120)));

    test('20,000 camelCase humps', () {
      requireScaling();
      final text = List<String>.filled(20000, 'Ab').join();
      final took = time(() => worst.scanText(text));
      expect(took, lessThan(hangGuard));
    }, timeout: const Timeout(Duration(seconds: 120)));

    test('a name is still found at the end of a long run', () {
      requireScaling();
      final text = '${List<String>.filled(5000, 'a').join('.')}.oldshop';
      expect(ids(text), contains('brand'));
      final text2 = 'oldshop.${List<String>.filled(5000, 'a').join('.')}';
      expect(ids(text2), contains('brand'));
    });
  });

  group('two megabytes of text', () {
    const megabytes = 2 * 1024 * 1024;

    String repeatTo(String unit, int length) =>
        List<String>.filled(length ~/ unit.length + 1, unit)
            .join()
            .substring(0, length);

    test('one line of ordinary words, every entry length possible', () {
      requireScaling();
      final text =
          repeatTo('the quick brown fox jumps over a lazy dog ', megabytes);
      final took = time(() => worst.scanText(text));
      expect(took, lessThan(hangGuard));
    });

    test('one megabyte of varied words (nothing repeats)', () {
      requireScaling();
      final rng = Random(11);
      final b = StringBuffer();
      while (b.length < megabytes ~/ 2) {
        b.write(String.fromCharCodes(List<int>.generate(
            2 + rng.nextInt(9), (_) => 97 + rng.nextInt(26))));
        b.write(' ');
      }
      final text = b.toString();
      final took = time(() => realistic.scanText(text));
      expect(took, lessThan(hangGuard));
    });

    test('one line of minified code', () {
      requireScaling();
      final text = repeatTo(
          'function a(b,c){return b.d.e(c)+f["g"]}var h=i.j(k,l);', megabytes);
      final took = time(() => realistic.scanText(text));
      expect(took, lessThan(hangGuard));
    });

    test('one line without any separator', () {
      requireScaling();
      final text = 'x' * megabytes;
      final took = time(() => worst.scanText(text));
      expect(took, lessThan(hangGuard));
    });

    test('one line of escapes', () {
      requireScaling();
      for (final unit in [
        r'o',
        '&#111;',
        '%6f',
        '%6f%20',
        r'o',
        r'\U0000006f',
        r'\\u006f',
        '&#x0000006f;',
        r'\',
        '&#x0',
      ]) {
        final text = repeatTo(unit, megabytes);
        final took = time(() => realistic.scanText(text));
        expect(took, lessThan(hangGuard), reason: unit);
      }
    });

    test('one line of non-ASCII text and of Arabic', () {
      requireScaling();
      final text = repeatTo('مرحبا été — ', megabytes);
      final took = time(() => realistic.scanText(text));
      expect(took, lessThan(hangGuard));
    });

    test('one line of invisible characters', () {
      requireScaling();
      for (final unit in ['a͏', 'a​', '️', 'aㅤb ']) {
        final text = repeatTo(unit, megabytes);
        final took = time(() => realistic.scanText(text));
        expect(took, lessThan(hangGuard), reason: unit.codeUnits.join(','));
      }
    });

    test('a hundred thousand short lines', () {
      requireScaling();
      final text = repeatTo('id = some.value-here\n', megabytes);
      final took = time(() => realistic.scanText(text));
      expect(took, lessThan(hangGuard));
    });

    test('a name inside a big text is still found, with its line number', () {
      final head = repeatTo('lorem ipsum dolor sit amet\n', megabytes);
      final hits = realistic.scanText('${head}the oldshop app\n$head');
      expect(hits.single.id, 'brand');
      expect(hits.single.line, head.split('\n').length);
    });
  });

  group('the length filter', () {
    test('a list with few lengths hashes few candidates', () {
      // Only candidates of a length some entry has are hashed. With a single
      // entry of seven characters, text with no seven-character candidate is
      // scanned in a fraction of the time it takes against a list that has
      // every length (where every candidate is hashed).
      final rng = Random(5);
      final b = StringBuffer();
      while (b.length < 200 * 1024) {
        // words of two to five letters: no word, and no run of up to four of
        // them, is seven characters long ... except by chance, which is fine
        b.write(String.fromCharCodes(List<int>.generate(
            2 + rng.nextInt(4), (_) => 97 + rng.nextInt(26))));
        b.write(' ');
      }
      final text = b.toString();
      final single = [
        DenylistEntry.fromPlain('brand', 'brand_name', 'hard', 'oldshop'),
      ];
      var ratio = 0.0;
      for (var attempt = 0; attempt < 3 && ratio <= 2; attempt++) {
        final few = scanMicros(single, text);
        final every = scanMicros(worstEntries, text);
        ratio = max(ratio, every / few);
      }
      expect(ratio, greaterThan(2),
          reason: 'a list with every length took only '
              '${ratio.toStringAsFixed(1)} times as long as a list with one');
    });
  });

  group('binary files', () {
    const size = 2 * 1024 * 1024;

    test('one megabyte of pseudo-random bytes', () {
      requireScaling();
      final rng = Random(3);
      final bytes = List<int>.generate(size ~/ 2, (_) => rng.nextInt(256));
      final took = time(() => realistic.scanBytes(bytes));
      expect(took, lessThan(hangGuard));
    });

    test('two megabytes of zeros and of 0xFF', () {
      requireScaling();
      for (final fill in [0, 0xff]) {
        final bytes = List<int>.filled(size, fill);
        final took = time(() => realistic.scanBytes(bytes));
        expect(took, lessThan(hangGuard), reason: 'fill $fill');
      }
    });

    test('two megabytes of NUL-interleaved text (UTF-16)', () {
      requireScaling();
      final unit = 'some text and a.dotted.name '.codeUnits;
      final bytes = <int>[
        for (var i = 0; i < size ~/ 2; i++) ...[unit[i % unit.length], 0]
      ];
      final took = time(() => realistic.scanBytes(bytes));
      expect(took, lessThan(hangGuard));
    });
  });
}
