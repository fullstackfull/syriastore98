import 'dart:io' show ZLibDecoder;
import 'dart:typed_data';

import 'zip_writer.dart' show crc32;

/// What the generator needs to know about a PNG: its size and whether it has
/// an alpha channel.
class PngInfo {
  const PngInfo(this.width, this.height, this.hasAlpha);
  final int width;
  final int height;
  final bool hasAlpha;
}

/// The result of [inspectPng]: either an [info] or the [problem] with the file.
class PngInspection {
  const PngInspection.ok(PngInfo this.info) : problem = null;
  const PngInspection.bad(String this.problem) : info = null;
  final PngInfo? info;
  final String? problem;
  bool get ok => info != null;
}

const List<int> _signature = <int>[
  0x89,
  0x50,
  0x4e,
  0x47,
  0x0d,
  0x0a,
  0x1a,
  0x0a
];

/// Colour type -> the bit depths the PNG specification allows with it.
const Map<int, Set<int>> _bitDepths = {
  0: {1, 2, 4, 8, 16},
  2: {8, 16},
  3: {1, 2, 4, 8},
  4: {8, 16},
  6: {8, 16},
};

/// Colour type -> samples per pixel.
const Map<int, int> _channels = {0: 1, 2: 3, 3: 1, 4: 2, 6: 4};

/// Checks that a PNG is what its header says, without producing the picture:
/// the signature, the chunk sequence the specification requires (IHDR first,
/// PLTE where the colour type needs one, the IDAT chunks consecutive, IEND last
/// and empty, no unknown critical chunk), every chunk's CRC, a sane size, an
/// IHDR whose colour type, bit depth, compression, filter and interlace values
/// are all defined, no animation, and **the pixel data**: the concatenated IDAT
/// is inflated (with a hard output cap, so a decompression bomb costs nothing),
/// its zlib trailer must be present and match, it must be exactly the number of
/// bytes the declared size, colour type, bit depth and interlace imply
/// (`height * (1 + row bytes)`, summed over the seven passes for Adam7), and
/// every scanline must start with a defined filter type (0-4). So a file that
/// passes has the size and alpha it claims and the platform tools (aapt2,
/// actool, Flutter's decoder) will find the structure they expect. A merchant
/// file that passes still has to be a picture a designer approved.
PngInspection inspectPng(List<int> bytes, {int maxPixels = 64 * 1024 * 1024}) {
  if (bytes.length < 8 + 25 + 12 || !_listStartsWith(bytes, _signature)) {
    return const PngInspection.bad('not a PNG file');
  }
  final u8 = bytes is Uint8List ? bytes : Uint8List.fromList(bytes);
  final data = ByteData.sublistView(u8);
  var pos = 8;
  var first = true;
  var sawEnd = false;
  var sawPlte = false;
  var sawTrns = false;
  var sawIdat = false;
  var idatRunClosed = false;
  var paletteEntries = 0;
  int width = 0, height = 0, colorType = -1, bitDepth = 0, interlace = 0;
  final idat = <Uint8List>[];
  while (pos < u8.length) {
    if (sawEnd) {
      return const PngInspection.bad('data after the IEND chunk');
    }
    if (pos + 12 > u8.length) {
      return const PngInspection.bad('truncated chunk');
    }
    final length = data.getUint32(pos);
    if (length > 0x7fffffff || pos + 12 + length > u8.length) {
      return const PngInspection.bad('truncated chunk');
    }
    // A chunk type is four ASCII letters; anything else is not echoed.
    for (var k = pos + 4; k < pos + 8; k++) {
      final c = u8[k];
      if (!((c >= 0x41 && c <= 0x5a) || (c >= 0x61 && c <= 0x7a))) {
        return const PngInspection.bad('malformed chunk type');
      }
    }
    final type = String.fromCharCodes(u8, pos + 4, pos + 8);
    final body = Uint8List.sublistView(u8, pos + 8, pos + 8 + length);
    final stored = data.getUint32(pos + 8 + length);
    if (crc32(Uint8List.sublistView(u8, pos + 4, pos + 8 + length)) != stored) {
      return PngInspection.bad('bad checksum in chunk $type');
    }
    if (first && type != 'IHDR') {
      return const PngInspection.bad('IHDR is not the first chunk');
    }
    // The IDAT chunks must form one unbroken run.
    if (sawIdat && type != 'IDAT') {
      idatRunClosed = true;
    }
    switch (type) {
      case 'IHDR':
        if (!first || length != 13) {
          return const PngInspection.bad('malformed IHDR');
        }
        width = data.getUint32(pos + 8);
        height = data.getUint32(pos + 12);
        bitDepth = body[8];
        colorType = body[9];
        interlace = body[12];
        // Divide instead of multiplying: the product of two 32-bit values
        // wraps around in 64-bit integers and would slip past the limit.
        if (width < 1 || height < 1 || width > maxPixels ~/ height) {
          return const PngInspection.bad('implausible image size');
        }
        if (!_bitDepths.containsKey(colorType)) {
          return const PngInspection.bad('unknown colour type');
        }
        if (!_bitDepths[colorType]!.contains(bitDepth)) {
          return const PngInspection.bad(
              'the bit depth is not defined for this colour type');
        }
        if (body[10] != 0) {
          return const PngInspection.bad('unknown compression method');
        }
        if (body[11] != 0) {
          return const PngInspection.bad('unknown filter method');
        }
        if (interlace != 0 && interlace != 1) {
          return const PngInspection.bad('unknown interlace method');
        }
      case 'PLTE':
        if (colorType == 0 || colorType == 4) {
          return const PngInspection.bad(
              'a palette is not allowed for this colour type');
        }
        if (sawPlte) {
          return const PngInspection.bad('more than one palette');
        }
        if (sawIdat || sawTrns) {
          return const PngInspection.bad(
              'the palette comes after the image data or the transparency');
        }
        paletteEntries = length ~/ 3;
        if (length == 0 ||
            length % 3 != 0 ||
            paletteEntries > 256 ||
            (colorType == 3 && paletteEntries > (1 << bitDepth))) {
          return const PngInspection.bad('bad palette size');
        }
        sawPlte = true;
      case 'IDAT':
        if (idatRunClosed) {
          return const PngInspection.bad(
              'the image data chunks are not consecutive');
        }
        sawIdat = true;
        idat.add(body);
      case 'tRNS':
        if (colorType == 4 || colorType == 6) {
          return const PngInspection.bad(
              'tRNS is not allowed with an alpha channel');
        }
        if (sawTrns) {
          return const PngInspection.bad('more than one tRNS');
        }
        if (sawIdat) {
          return const PngInspection.bad('tRNS comes after the image data');
        }
        final ok = switch (colorType) {
          0 => length == 2,
          2 => length == 6,
          _ => sawPlte && length >= 1 && length <= paletteEntries,
        };
        if (!ok) {
          return const PngInspection.bad('bad tRNS chunk');
        }
        sawTrns = true;
      case 'acTL':
        return const PngInspection.bad('animated PNG');
      case 'IEND':
        if (length != 0) {
          return const PngInspection.bad('malformed IEND');
        }
        sawEnd = true;
      default:
        // An uppercase first letter marks a chunk a decoder must understand.
        if (type.codeUnitAt(0) <= 0x5a) {
          return const PngInspection.bad('an unsupported critical chunk');
        }
    }
    first = false;
    pos += 12 + length;
  }
  if (!sawIdat || !sawEnd) {
    return const PngInspection.bad('missing IDAT or IEND');
  }
  if (colorType == 3 && !sawPlte) {
    return const PngInspection.bad('the palette is missing');
  }
  final dataProblem =
      _checkImageData(idat, width, height, colorType, bitDepth, interlace);
  if (dataProblem != null) {
    return PngInspection.bad(dataProblem);
  }
  // tRNS means transparency for every colour type: a palette entry's alpha for
  // type 3, a colour key (one fully transparent colour) for types 0 and 2.
  final alpha = colorType == 4 || colorType == 6 || sawTrns;
  return PngInspection.ok(PngInfo(width, height, alpha));
}

/// The scanline groups of an image: `(bytes per row including the filter byte,
/// number of rows)`, in the order they appear in the data stream. One group
/// without interlace, up to seven (the Adam7 passes) with it.
List<(int, int)> _scanlineGroups(
    int width, int height, int bitsPerPixel, bool interlaced) {
  int rowBytes(int w) => 1 + (w * bitsPerPixel + 7) ~/ 8;
  if (!interlaced) {
    return [(rowBytes(width), height)];
  }
  const xStart = [0, 4, 0, 2, 0, 1, 0];
  const yStart = [0, 0, 4, 0, 2, 0, 1];
  const xStep = [8, 8, 4, 4, 2, 2, 1];
  const yStep = [8, 8, 8, 4, 4, 2, 2];
  final groups = <(int, int)>[];
  for (var p = 0; p < 7; p++) {
    final w =
        width > xStart[p] ? (width - xStart[p] + xStep[p] - 1) ~/ xStep[p] : 0;
    final h = height > yStart[p]
        ? (height - yStart[p] + yStep[p] - 1) ~/ yStep[p]
        : 0;
    if (w > 0 && h > 0) {
      groups.add((rowBytes(w), h));
    }
  }
  return groups;
}

/// Inflates [idat] (the IDAT chunk bodies, in order) and checks it against the
/// size the header implies. Null when the data is right, else the problem.
String? _checkImageData(List<Uint8List> idat, int width, int height,
    int colorType, int bitDepth, int interlace) {
  final groups = _scanlineGroups(
      width, height, _channels[colorType]! * bitDepth, interlace == 1);
  var expected = 0;
  for (final (rowLen, rows) in groups) {
    expected += rowLen * rows;
  }
  var compressed = 0;
  for (final part in idat) {
    compressed += part.length;
  }
  if (compressed < 6) {
    return 'the image data is not a zlib stream';
  }
  final sink = _PixelSink(expected, groups);
  try {
    final decoder = ZLibDecoder().startChunkedConversion(sink);
    // Small slices keep the overshoot past the cap small whatever the ratio.
    const slice = 4096;
    for (final part in idat) {
      for (var i = 0; i < part.length; i += slice) {
        final end = i + slice < part.length ? i + slice : part.length;
        decoder.add(Uint8List.sublistView(part, i, end));
      }
    }
    decoder.close();
  } on _PixelData catch (e) {
    return e.problem;
  } on FormatException {
    return 'the image data is damaged (not a valid zlib stream)';
  }
  if (sink.total != expected) {
    return 'the image data is ${sink.total} bytes but the header implies '
        '$expected';
  }
  // The decoder does not notice a stream that simply stops: the zlib trailer
  // (Adler-32 of the output, big endian) has to be the last four bytes.
  final tail = _lastFour(idat);
  final stored = (tail[0] << 24) | (tail[1] << 16) | (tail[2] << 8) | tail[3];
  if (stored != sink.adler) {
    return 'the image data is truncated or has bytes after the zlib stream';
  }
  return null;
}

List<int> _lastFour(List<Uint8List> parts) {
  final out = <int>[];
  for (var i = parts.length - 1; i >= 0 && out.length < 4; i--) {
    for (var j = parts[i].length - 1; j >= 0 && out.length < 4; j--) {
      out.insert(0, parts[i][j]);
    }
  }
  return out;
}

/// A defect found while the data streams through [_PixelSink].
class _PixelData implements Exception {
  _PixelData(this.problem);
  final String problem;
}

/// Receives the inflated bytes: counts them (aborting as soon as there are more
/// than the header implies), tracks their Adler-32 and checks the filter type
/// byte that starts every scanline. Nothing is kept.
class _PixelSink implements Sink<List<int>> {
  _PixelSink(this.expected, this._groups) {
    _rowLen = _groups[0].$1;
    _rowsLeft = _groups[0].$2;
  }

  final int expected;
  final List<(int, int)> _groups;
  int total = 0;
  int _a = 1;
  int _b = 0;
  int _group = 0;
  late int _rowLen;
  late int _rowsLeft;
  // Absolute offset of the next scanline's filter byte.
  int _nextFilter = 0;

  int get adler => (_b << 16) | _a;

  @override
  void add(List<int> data) {
    final chunk = data is Uint8List ? data : Uint8List.fromList(data);
    final base = total;
    total += chunk.length;
    if (total > expected) {
      throw _PixelData('the image data is longer than the header implies '
          '($expected bytes)');
    }
    // Adler-32, reduced every 5552 bytes (the largest run that cannot overflow).
    var a = _a, b = _b;
    for (var i = 0; i < chunk.length;) {
      final end = i + 5552 < chunk.length ? i + 5552 : chunk.length;
      for (; i < end; i++) {
        a += chunk[i];
        b += a;
      }
      a %= 65521;
      b %= 65521;
    }
    _a = a;
    _b = b;
    while (_nextFilter < total) {
      if (chunk[_nextFilter - base] > 4) {
        throw _PixelData('a scanline starts with a filter type that does not '
            'exist');
      }
      _nextFilter += _rowLen;
      if (--_rowsLeft == 0 && _group + 1 < _groups.length) {
        _group++;
        _rowLen = _groups[_group].$1;
        _rowsLeft = _groups[_group].$2;
      }
    }
  }

  @override
  void close() {}
}

bool _listStartsWith(List<int> bytes, List<int> prefix) {
  for (var i = 0; i < prefix.length; i++) {
    if (bytes[i] != prefix[i]) {
      return false;
    }
  }
  return true;
}
