import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:flutter_test/flutter_test.dart';

import '../../tool/merchant_generator/png_info.dart';
import '../../tool/merchant_generator/zip_writer.dart' show crc32;
import 'synthetic_merchants.dart';

/// Builds a PNG from raw chunks (type, body), computing each CRC.
Uint8List png(List<(String, List<int>)> chunks,
    {List<int> signature = const [
      0x89,
      0x50,
      0x4e,
      0x47,
      0x0d,
      0x0a,
      0x1a,
      0x0a
    ]}) {
  final out = BytesBuilder()..add(signature);
  for (final (type, body) in chunks) {
    final len = ByteData(4)..setUint32(0, body.length);
    out.add(len.buffer.asUint8List());
    final typed = [...type.codeUnits, ...body];
    out.add(typed);
    final crc = ByteData(4)..setUint32(0, crc32(typed));
    out.add(crc.buffer.asUint8List());
  }
  return out.toBytes();
}

List<int> ihdr(int w, int h, int colorType,
    {int depth = 8, int compression = 0, int filter = 0, int interlace = 0}) {
  final d = ByteData(13)
    ..setUint32(0, w)
    ..setUint32(4, h)
    ..setUint8(8, depth)
    ..setUint8(9, colorType)
    ..setUint8(10, compression)
    ..setUint8(11, filter)
    ..setUint8(12, interlace);
  return d.buffer.asUint8List();
}

/// The number of inflated bytes a PNG of this shape must have, worked out from
/// the specification's Adam7 pass matrix (not from the implementation's
/// formula): every scanline is a filter byte and its pixels.
int expectedBytes(int w, int h, int colorType, int depth,
    {bool interlaced = false}) {
  final bitsPerPixel = const {0: 1, 2: 3, 3: 1, 4: 2, 6: 4}[colorType]! * depth;
  int row(int pixels) => 1 + (pixels * bitsPerPixel + 7) ~/ 8;
  if (!interlaced) return h * row(w);
  const pattern = [
    [1, 6, 4, 6, 2, 6, 4, 6],
    [7, 7, 7, 7, 7, 7, 7, 7],
    [5, 6, 5, 6, 5, 6, 5, 6],
    [7, 7, 7, 7, 7, 7, 7, 7],
    [3, 6, 4, 6, 3, 6, 4, 6],
    [7, 7, 7, 7, 7, 7, 7, 7],
    [5, 6, 5, 6, 5, 6, 5, 6],
    [7, 7, 7, 7, 7, 7, 7, 7],
  ];
  var total = 0;
  for (var pass = 1; pass <= 7; pass++) {
    for (var y = 0; y < h; y++) {
      var count = 0;
      for (var x = 0; x < w; x++) {
        if (pattern[y % 8][x % 8] == pass) count++;
      }
      if (count > 0) total += row(count);
    }
  }
  return total;
}

/// A zlib stream of [n] zero bytes (every scanline: filter "None", black).
Uint8List zlibZeros(int n) {
  final out = BytesBuilder();
  final sink = ZLibEncoder(level: 9)
      .startChunkedConversion(ByteConversionSink.withCallback(out.add));
  const block = 1 << 20;
  final zeros = Uint8List(block);
  for (var left = n; left > 0; left -= block) {
    sink.add(left >= block ? zeros : Uint8List.sublistView(zeros, 0, left));
  }
  sink.close();
  return out.toBytes();
}

/// The IDAT chunk a well-formed image of this shape has.
(String, List<int>) idatFor(int w, int h, int colorType,
        {int depth = 8, bool interlaced = false}) =>
    (
      'IDAT',
      zlibZeros(expectedBytes(w, h, colorType, depth, interlaced: interlaced))
    );

(String, List<int>) plte(int entries) =>
    ('PLTE', List<int>.generate(entries * 3, (i) => i & 0xff));

const _iend = ('IEND', <int>[]);

/// A complete, valid PNG of this shape.
Uint8List valid(int w, int h, int colorType,
    {int depth = 8, bool interlaced = false}) {
  return png([
    (
      'IHDR',
      ihdr(w, h, colorType, depth: depth, interlace: interlaced ? 1 : 0)
    ),
    if (colorType == 3) plte(1 << depth > 256 ? 256 : 1 << depth),
    idatFor(w, h, colorType, depth: depth, interlaced: interlaced),
    _iend,
  ]);
}

void main() {
  group('a valid PNG', () {
    test('reports its size and alpha as built by the standard library', () {
      final rgb = inspectPng(pngBytes(120, 80));
      expect(rgb.ok, isTrue, reason: rgb.problem);
      expect((rgb.info!.width, rgb.info!.height, rgb.info!.hasAlpha),
          (120, 80, false));
      final rgba = inspectPng(pngBytes(33, 7, alpha: true));
      expect((rgba.info!.width, rgba.info!.height, rgba.info!.hasAlpha),
          (33, 7, true));
    });

    test('colour types 4 and 6 have alpha, palette images only with tRNS', () {
      bool? alpha(int type, {bool trns = false}) {
        final r = inspectPng(png([
          ('IHDR', ihdr(4, 4, type)),
          if (type == 3) plte(4),
          if (trns) ('tRNS', [0]),
          idatFor(4, 4, type),
          _iend,
        ]));
        expect(r.ok, isTrue, reason: '$type: ${r.problem}');
        return r.info?.hasAlpha;
      }

      expect(alpha(0), false);
      expect(alpha(2), false);
      expect(alpha(3), false);
      expect(alpha(3, trns: true), true);
      expect(alpha(4), true);
      expect(alpha(6), true);
    });

    test('a colour-key tRNS makes grayscale and RGB images transparent too',
        () {
      // PNG spec: tRNS on colour types 0 and 2 names one colour that is fully
      // transparent. The App Store rejects such an icon like any other alpha.
      for (final type in [0, 2]) {
        final r = inspectPng(png([
          ('IHDR', ihdr(4, 4, type)),
          ('tRNS', type == 0 ? [0, 255] : [0, 255, 0, 255, 0, 255]),
          idatFor(4, 4, type),
          _iend,
        ]));
        expect(r.info?.hasAlpha, true, reason: 'colour type $type');
      }
    });

    test('ancillary chunks between the data are accepted', () {
      final r = inspectPng(png([
        ('IHDR', ihdr(4, 4, 6)),
        ('gAMA', [0, 1, 0x86, 0xa0]),
        ('tEXt', 'Comment\u0000made by a test'.codeUnits),
        idatFor(4, 4, 6),
        ('tIME', [7, 234, 10, 22, 12, 0, 0]),
        _iend,
      ]));
      expect(r.ok, isTrue, reason: r.problem);
    });

    test('the IDAT stream may be split over several chunks', () {
      final whole = zlibZeros(expectedBytes(16, 16, 6, 8));
      final cut = whole.length ~/ 2;
      final r = inspectPng(png([
        ('IHDR', ihdr(16, 16, 6)),
        ('IDAT', whole.sublist(0, cut)),
        ('IDAT', whole.sublist(cut, cut + 1)),
        ('IDAT', whole.sublist(cut + 1)),
        _iend,
      ]));
      expect(r.ok, isTrue, reason: r.problem);
    });

    test('every colour type / bit depth the specification defines', () {
      const combos = {
        0: [1, 2, 4, 8, 16],
        2: [8, 16],
        3: [1, 2, 4, 8],
        4: [8, 16],
        6: [8, 16],
      };
      for (final e in combos.entries) {
        for (final depth in e.value) {
          for (final (w, h) in [(1, 1), (5, 3), (17, 9)]) {
            final r = inspectPng(valid(w, h, e.key, depth: depth));
            expect(r.ok, isTrue,
                reason: 'type ${e.key} depth $depth ${w}x$h: ${r.problem}');
          }
        }
      }
    });

    test('Adam7 interlaced images, including ones with empty passes', () {
      for (final type in [0, 2, 3, 4, 6]) {
        for (final (w, h) in [
          (1, 1),
          (2, 1),
          (1, 2),
          (3, 3),
          (5, 7),
          (8, 8),
          (9, 9),
          (33, 17),
        ]) {
          final r = inspectPng(valid(w, h, type, interlaced: true));
          expect(r.ok, isTrue, reason: 'type $type ${w}x$h: ${r.problem}');
        }
      }
    });

    test('the pass sizes of an 8x8 RGBA image are the specification\'s', () {
      // 1x1, 1x1, 2x1, 2x2, 4x2, 4x4, 8x4 pixels, 5 bytes of filter + pixels
      // per pixel row: 5+5+9+18+34+68+132.
      expect(expectedBytes(8, 8, 6, 8, interlaced: true), 271);
      expect(expectedBytes(8, 8, 6, 8), 8 * (1 + 32));
    });
  });

  group('structural defects', () {
    String? problem(Uint8List bytes, {int maxPixels = 64 * 1024 * 1024}) =>
        inspectPng(bytes, maxPixels: maxPixels).problem;
    final idat44 = idatFor(4, 4, 6);

    test('not a PNG', () {
      expect(
          problem(Uint8List.fromList(List.filled(100, 65))), 'not a PNG file');
      expect(problem(Uint8List(0)), 'not a PNG file');
      expect(
          problem(png([('IHDR', ihdr(4, 4, 6)), idat44, _iend],
              signature: [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0b])),
          'not a PNG file');
    });

    test('a flipped byte fails the checksum', () {
      final good = png([('IHDR', ihdr(4, 4, 6)), idat44, _iend]);
      final bad = Uint8List.fromList(good)..[20] ^= 0xff;
      expect(problem(bad), contains('bad checksum'));
    });

    test('truncated files', () {
      final good = png([('IHDR', ihdr(4, 4, 6)), idat44, _iend]);
      expect(problem(good.sublist(0, good.length - 5)), isNotNull);
      expect(problem(good.sublist(0, 40)), isNotNull);
    });

    test('IHDR must come first and be 13 bytes', () {
      expect(problem(png([idat44, ('IHDR', ihdr(4, 4, 6)), _iend])),
          'IHDR is not the first chunk');
      expect(
          problem(png([
            ('IHDR', [1, 2, 3]),
            idat44,
            _iend
          ])),
          'malformed IHDR');
      expect(
          problem(png([
            ('IHDR', ihdr(4, 4, 6)),
            ('IHDR', ihdr(4, 4, 6)),
            idat44,
            _iend
          ])),
          'malformed IHDR');
    });

    test('IDAT and IEND are required, and nothing may follow IEND', () {
      expect(problem(png([('IHDR', ihdr(4, 4, 6)), _iend])),
          'missing IDAT or IEND');
      expect(problem(png([('IHDR', ihdr(4, 4, 6)), idat44])),
          'missing IDAT or IEND');
      expect(
          problem(png([
            ('IHDR', ihdr(4, 4, 6)),
            idat44,
            _iend,
            ('tEXt', [65])
          ])),
          'data after the IEND chunk');
    });

    test('animated PNG is refused', () {
      expect(
          problem(png([
            ('IHDR', ihdr(4, 4, 6)),
            ('acTL', [0, 0, 0, 2, 0, 0, 0, 0]),
            idat44,
            _iend,
          ])),
          'animated PNG');
    });

    test('zero, absurd and unknown values', () {
      expect(problem(png([('IHDR', ihdr(0, 4, 6)), idat44, _iend])),
          'implausible image size');
      expect(problem(png([('IHDR', ihdr(100000, 100000, 6)), idat44, _iend])),
          'implausible image size');
      // width * height wraps around in 64-bit arithmetic for these.
      for (final (w, h) in [
        (4294967295, 4294967295),
        (3037000500, 3037000500),
        (4294967295, 2147483649),
        (2147483648, 2147483648),
        (4294967295, 1),
      ]) {
        expect(problem(png([('IHDR', ihdr(w, h, 6)), idat44, _iend])),
            'implausible image size',
            reason: '$w x $h');
      }
      // The largest sane size passes the size check; the (here tiny) data then
      // fails the pixel-data check, which is a different message.
      expect(problem(png([('IHDR', ihdr(8192, 8192, 6)), idat44, _iend])),
          isNot('implausible image size'));
      expect(problem(png([('IHDR', ihdr(4, 4, 5)), idat44, _iend])),
          'unknown colour type');
      expect(
          problem(png([('IHDR', ihdr(100, 100, 6)), idat44, _iend]),
              maxPixels: 99),
          'implausible image size');
    });

    test('a chunk type that is not four letters is not echoed', () {
      final bad = png([
        ('IHDR', ihdr(4, 4, 6)),
        ('ab\u0001d', [1]),
        idat44,
        _iend,
      ]);
      expect(problem(bad), 'malformed chunk type');
    });

    test('an unknown critical chunk is refused, an ancillary one is not', () {
      expect(
          problem(png([
            ('IHDR', ihdr(4, 4, 6)),
            ('ABCD', [1]),
            idat44,
            _iend
          ])),
          'an unsupported critical chunk');
      expect(
          problem(png([
            ('IHDR', ihdr(4, 4, 6)),
            ('abcd', [1]),
            idat44,
            _iend
          ])),
          isNull);
    });

    test('IEND carries no data; the IDAT chunks are one unbroken run', () {
      expect(
          problem(png([
            ('IHDR', ihdr(4, 4, 6)),
            idat44,
            ('IEND', [1])
          ])),
          'malformed IEND');
      final whole = zlibZeros(expectedBytes(4, 4, 6, 8));
      expect(
          problem(png([
            ('IHDR', ihdr(4, 4, 6)),
            ('IDAT', whole.sublist(0, 8)),
            ('tEXt', [65]),
            ('IDAT', whole.sublist(8)),
            _iend,
          ])),
          'the image data chunks are not consecutive');
    });
  });

  group('the header fields the specification defines', () {
    String? problem(List<int> header,
        {List<(String, List<int>)> extra = const [],
        (String, List<int>)? data}) {
      return inspectPng(png([
        ('IHDR', header),
        ...extra,
        data ?? idatFor(48, 48, 2),
        _iend,
      ])).problem;
    }

    test('a bit depth that does not go with the colour type', () {
      const valid = {
        0: {1, 2, 4, 8, 16},
        2: {8, 16},
        3: {1, 2, 4, 8},
        4: {8, 16},
        6: {8, 16},
      };
      for (final type in valid.keys) {
        for (final depth in [0, 1, 2, 3, 4, 5, 7, 8, 9, 15, 16, 32, 255]) {
          if (valid[type]!.contains(depth)) continue;
          expect(
              problem(ihdr(48, 48, type, depth: depth),
                  extra: [if (type == 3) plte(4)]),
              'the bit depth is not defined for this colour type',
              reason: 'type $type depth $depth');
        }
      }
    });

    test('compression, filter and interlace methods', () {
      expect(problem(ihdr(48, 48, 2, compression: 7)),
          'unknown compression method');
      expect(problem(ihdr(48, 48, 2, filter: 9)), 'unknown filter method');
      for (final bad in [2, 5, 255]) {
        expect(problem(ihdr(48, 48, 2, interlace: bad)),
            'unknown interlace method',
            reason: '$bad');
      }
    });

    test('a palette image needs a palette; other types may not have a tiny one',
        () {
      expect(
          inspectPng(
                  png([('IHDR', ihdr(48, 48, 3)), idatFor(48, 48, 3), _iend]))
              .problem,
          'the palette is missing');
    });
  });

  group('the palette and the transparency chunks', () {
    String? problem(int colorType, List<(String, List<int>)> between,
        {int depth = 8, int w = 4, int h = 4, bool plteAfterData = false}) {
      return inspectPng(png([
        ('IHDR', ihdr(w, h, colorType, depth: depth)),
        ...between,
        idatFor(w, h, colorType, depth: depth),
        _iend,
      ])).problem;
    }

    test('a palette with colour types 0 and 4 is refused', () {
      for (final type in [0, 4]) {
        expect(problem(type, [plte(2)]),
            'a palette is not allowed for this colour type',
            reason: '$type');
      }
    });

    test('colour types 2 and 6 may carry a suggested palette', () {
      for (final type in [2, 6]) {
        expect(problem(type, [plte(16)]), isNull, reason: '$type');
      }
    });

    test('palette sizes', () {
      expect(problem(3, [('PLTE', <int>[])]), 'bad palette size');
      expect(
          problem(3, [
            ('PLTE', [1, 2, 3, 4])
          ]),
          'bad palette size');
      expect(problem(3, [plte(257)]), 'bad palette size');
      expect(problem(3, [plte(5)], depth: 2), 'bad palette size');
      expect(problem(3, [plte(4)], depth: 2), isNull);
      expect(problem(3, [plte(256)]), isNull);
      expect(problem(3, [plte(1)], depth: 1), isNull);
    });

    test('two palettes, and a palette after tRNS or the data', () {
      expect(problem(3, [plte(2), plte(2)]), 'more than one palette');
      // One palette only, so the ordering rule is what rejects it: a suggested
      // palette (colour type 2) that follows the transparency chunk.
      expect(
          problem(2, [
            ('tRNS', [0, 0, 0, 0, 0, 0]),
            plte(2)
          ]),
          'the palette comes after the image data or the transparency');
      expect(
          inspectPng(png(
                  [('IHDR', ihdr(4, 4, 3)), idatFor(4, 4, 3), plte(2), _iend]))
              .problem,
          'the palette comes after the image data or the transparency');
    });

    test('tRNS has the length its colour type needs', () {
      expect(
          problem(0, [
            ('tRNS', [0, 1])
          ]),
          isNull);
      expect(
          problem(0, [
            ('tRNS', [0])
          ]),
          'bad tRNS chunk');
      expect(problem(0, [('tRNS', List.filled(6, 0))]), 'bad tRNS chunk');
      expect(problem(2, [('tRNS', List.filled(6, 0))]), isNull);
      expect(
          problem(2, [
            ('tRNS', [0, 1])
          ]),
          'bad tRNS chunk');
      expect(
          problem(3, [
            plte(4),
            ('tRNS', [0, 1, 2, 3])
          ]),
          isNull);
      expect(
          problem(3, [plte(4), ('tRNS', List.filled(5, 0))]), 'bad tRNS chunk');
      expect(problem(3, [plte(4), ('tRNS', <int>[])]), 'bad tRNS chunk');
      // a palette image's transparency needs the palette first
      expect(
          problem(3, [
            ('tRNS', [0]),
            plte(4)
          ]),
          'bad tRNS chunk');
    });

    test('tRNS is refused with an alpha channel, twice, and after the data',
        () {
      for (final type in [4, 6]) {
        expect(
            problem(type, [
              ('tRNS', [0, 0])
            ]),
            'tRNS is not allowed with an alpha channel',
            reason: '$type');
      }
      expect(
          problem(0, [
            ('tRNS', [0, 1]),
            ('tRNS', [0, 1])
          ]),
          'more than one tRNS');
      expect(
          inspectPng(png([
            ('IHDR', ihdr(4, 4, 0)),
            idatFor(4, 4, 0),
            ('tRNS', [0, 1]),
            _iend
          ])).problem,
          'tRNS comes after the image data');
    });
  });

  group('the declared size is tied to the pixel data', () {
    String? problem(Uint8List bytes) => inspectPng(bytes).problem;
    final small = idatFor(48, 48, 2);

    test('a header that lies about the size of the picture', () {
      // IDAT for 48x48, IHDR for 1024x1024 (an App Store icon slot) and for
      // 65535x1024.
      for (final (w, h) in [(1024, 1024), (65535, 1024), (49, 48), (48, 47)]) {
        final r = inspectPng(png([('IHDR', ihdr(w, h, 2)), small, _iend]));
        expect(r.ok, isFalse, reason: '$w x $h');
        expect(r.problem, contains('the header implies'), reason: '$w x $h');
      }
    });

    test('a colour type that does not match the data', () {
      // RGB data under an RGBA header (and the other way round).
      expect(
          problem(png([('IHDR', ihdr(48, 48, 6)), small, _iend])), isNotNull);
      expect(
          problem(png([('IHDR', ihdr(48, 48, 2)), idatFor(48, 48, 6), _iend])),
          isNotNull);
      expect(problem(png([('IHDR', ihdr(48, 48, 2, depth: 16)), small, _iend])),
          isNotNull);
    });

    test('interlace claimed but not present, and the other way round', () {
      expect(
          problem(png([
            ('IHDR', ihdr(20, 20, 2, interlace: 1)),
            idatFor(20, 20, 2),
            _iend
          ])),
          contains('the header implies'));
      expect(
          problem(png([
            ('IHDR', ihdr(20, 20, 2)),
            idatFor(20, 20, 2, interlaced: true),
            _iend
          ])),
          contains('the header implies'));
    });

    test('one byte too many or too few is refused', () {
      for (final delta in [-1, 1]) {
        final n = expectedBytes(7, 5, 2, 8) + delta;
        final r = inspectPng(
            png([('IHDR', ihdr(7, 5, 2)), ('IDAT', zlibZeros(n)), _iend]));
        expect(r.problem, contains('the header implies'), reason: '$delta');
      }
    });

    test('random bytes, a stream that is cut, or corrupt, or has a tail', () {
      final good = zlibZeros(expectedBytes(48, 48, 2, 8));
      String? withIdat(List<int> idat) =>
          problem(png([('IHDR', ihdr(48, 48, 2)), ('IDAT', idat), _iend]));
      expect(withIdat(List.generate(300, (i) => (i * 131 + 7) & 0xff)),
          'the image data is damaged (not a valid zlib stream)');
      expect(withIdat([0x78, 0x9c]), 'the image data is not a zlib stream');
      expect(withIdat(good), isNull);
      expect(withIdat(good.sublist(0, good.length - 1)),
          'the image data is truncated or has bytes after the zlib stream');
      expect(withIdat(good.sublist(0, good.length - 5)),
          'the image data is truncated or has bytes after the zlib stream');
      expect(withIdat(good.sublist(0, good.length ~/ 2)), isNotNull);
      expect(withIdat([...good, 1, 2, 3, 4, 5]),
          'the image data is truncated or has bytes after the zlib stream');
      final corrupt = Uint8List.fromList(good);
      corrupt[corrupt.length ~/ 2] ^= 0xff;
      expect(withIdat(corrupt), isNotNull);
      final badAdler = Uint8List.fromList(good)..[good.length - 1] ^= 0xff;
      expect(withIdat(badAdler), isNotNull);
    });

    test('a scanline with a filter type that does not exist', () {
      final n = expectedBytes(6, 6, 2, 8);
      final raw = Uint8List(n);
      raw[1 + 6 * 3] = 9; // the second row's filter byte
      final r = inspectPng(png([
        ('IHDR', ihdr(6, 6, 2)),
        ('IDAT', ZLibEncoder().convert(raw)),
        _iend
      ]));
      expect(r.problem,
          'a scanline starts with a filter type that does not exist');
      // filter bytes 0-4 are all fine
      for (var f = 0; f <= 4; f++) {
        final ok = Uint8List(n);
        for (var row = 0; row < 6; row++) {
          ok[row * (1 + 6 * 3)] = f;
        }
        expect(
            inspectPng(png([
              ('IHDR', ihdr(6, 6, 2)),
              ('IDAT', ZLibEncoder().convert(ok)),
              _iend
            ])).ok,
            isTrue,
            reason: 'filter $f');
      }
    });

    test('a decompression bomb is stopped at the declared size', () {
      // 300 MiB of zeros in about 300 KB, under a 100x100 header.
      final bomb = zlibZeros(300 * 1024 * 1024);
      expect(bomb.length, lessThan(8 * 1024 * 1024));
      final clock = Stopwatch()..start();
      final r =
          inspectPng(png([('IHDR', ihdr(100, 100, 2)), ('IDAT', bomb), _iend]));
      expect(r.problem, contains('longer than the header implies'));
      expect(clock.elapsed, lessThan(const Duration(seconds: 3)));
    });
  });

  group('speed on valid files', () {
    test('a large valid image is checked in a reasonable time', () {
      // 4096 x 4096 RGBA is 64 MiB inflated.
      final big = pngBytes(4096, 4096, alpha: true);
      final clock = Stopwatch()..start();
      final r = inspectPng(big);
      expect(r.ok, isTrue, reason: r.problem);
      expect(clock.elapsed, lessThan(const Duration(seconds: 20)));
    });

    test('the stub of the old tests is no longer a picture', () {
      const stub = [0x78, 0x9c, 0x63, 0x00, 0x00, 0x00, 0x02, 0x00, 0x01];
      final r =
          inspectPng(png([('IHDR', ihdr(4, 4, 6)), ('IDAT', stub), _iend]));
      expect(r.ok, isFalse);
    });
  });

  test('the file written to disk round-trips through the checker', () {
    final f = File('${Directory.systemTemp.path}/g2_png_probe.png');
    try {
      f.writeAsBytesSync(pngBytes(64, 64, alpha: true));
      expect(inspectPng(f.readAsBytesSync()).ok, isTrue);
    } finally {
      if (f.existsSync()) f.deleteSync();
    }
  });
}
