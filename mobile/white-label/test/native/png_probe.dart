import 'dart:io';
import 'dart:typed_data';

/// A minimal PNG reader for the native-asset tests: header fields, the chunk
/// list and (for 8-bit, non-interlaced RGB/RGBA/grey/grey+alpha) the pixels.
///
/// It exists so the tests can check exact dimensions, alpha rules and pixel
/// content of the template art without adding an image package. It is a probe,
/// not a general decoder: anything outside that subset throws a clear
/// [UnsupportedError] instead of guessing.
class PngProbe {
  PngProbe._(this.width, this.height, this.bitDepth, this.colorType,
      this.interlace, this.chunks, this._data);

  final int width;
  final int height;
  final int bitDepth;

  /// PNG colour type: 0 grey, 2 RGB, 3 palette, 4 grey+alpha, 6 RGBA.
  final int colorType;
  final int interlace;

  /// Chunk types in file order, for example `[IHDR, IDAT, IEND]`.
  final List<String> chunks;

  final Uint8List _data;

  static final List<int> _signature = [137, 80, 78, 71, 13, 10, 26, 10];

  /// Reads the header and the chunk list. Pixels are decoded on demand.
  factory PngProbe.parse(List<int> bytes, {String label = 'PNG'}) {
    final data = Uint8List.fromList(bytes);
    if (data.length < 33) {
      throw FormatException('$label: shorter than a PNG header');
    }
    for (var i = 0; i < 8; i++) {
      if (data[i] != _signature[i]) {
        throw FormatException('$label: not a PNG (bad signature)');
      }
    }
    final view = ByteData.sublistView(data);
    final chunks = <String>[];
    var offset = 8;
    while (offset + 8 <= data.length) {
      final length = view.getUint32(offset);
      chunks.add(String.fromCharCodes(data.sublist(offset + 4, offset + 8)));
      offset += 12 + length;
    }
    if (chunks.isEmpty || chunks.first != 'IHDR') {
      throw FormatException('$label: first chunk is not IHDR');
    }
    return PngProbe._(
      view.getUint32(16),
      view.getUint32(20),
      data[24],
      data[25],
      data[28],
      chunks,
      data,
    );
  }

  factory PngProbe.file(String path) =>
      PngProbe.parse(File(path).readAsBytesSync(), label: path);

  /// True when the file can carry transparency: an alpha colour type or a tRNS
  /// chunk.
  bool get hasAlpha =>
      colorType == 4 || colorType == 6 || chunks.contains('tRNS');

  int get _channels {
    switch (colorType) {
      case 0:
        return 1;
      case 2:
        return 3;
      case 4:
        return 2;
      case 6:
        return 4;
    }
    throw UnsupportedError('PNG colour type $colorType is not supported by '
        'the test probe (8-bit grey, grey+alpha, RGB and RGBA only)');
  }

  /// Decoded pixels as RGBA bytes, row by row (`width * height * 4`).
  Uint8List rgba() {
    if (bitDepth != 8 || interlace != 0) {
      throw UnsupportedError('PNG probe: only 8-bit non-interlaced images '
          '(got depth $bitDepth, interlace $interlace)');
    }
    final channels = _channels;
    final view = ByteData.sublistView(_data);
    final idat = BytesBuilder(copy: false);
    var offset = 8;
    while (offset + 8 <= _data.length) {
      final length = view.getUint32(offset);
      final type = String.fromCharCodes(_data.sublist(offset + 4, offset + 8));
      if (type == 'IDAT') {
        idat.add(_data.sublist(offset + 8, offset + 8 + length));
      }
      offset += 12 + length;
    }
    final raw = Uint8List.fromList(zlib.decode(idat.toBytes()));
    final stride = width * channels;
    if (raw.length != (stride + 1) * height) {
      throw FormatException('PNG probe: unexpected decoded length');
    }
    final pixels = Uint8List(stride * height);
    for (var y = 0; y < height; y++) {
      final filter = raw[y * (stride + 1)];
      final src = y * (stride + 1) + 1;
      final dst = y * stride;
      for (var x = 0; x < stride; x++) {
        final value = raw[src + x];
        final left = x >= channels ? pixels[dst + x - channels] : 0;
        final up = y > 0 ? pixels[dst - stride + x] : 0;
        final upLeft =
            (y > 0 && x >= channels) ? pixels[dst - stride + x - channels] : 0;
        int predicted;
        switch (filter) {
          case 0:
            predicted = 0;
          case 1:
            predicted = left;
          case 2:
            predicted = up;
          case 3:
            predicted = (left + up) >> 1;
          case 4:
            final p = left + up - upLeft;
            final pa = (p - left).abs();
            final pb = (p - up).abs();
            final pc = (p - upLeft).abs();
            predicted =
                (pa <= pb && pa <= pc) ? left : (pb <= pc ? up : upLeft);
          default:
            throw FormatException('PNG probe: bad filter type $filter');
        }
        pixels[dst + x] = (value + predicted) & 0xFF;
      }
    }
    final out = Uint8List(width * height * 4);
    for (var i = 0, j = 0; i < width * height; i++) {
      final p = i * channels;
      switch (channels) {
        case 1:
          out[j++] = pixels[p];
          out[j++] = pixels[p];
          out[j++] = pixels[p];
          out[j++] = 255;
        case 2:
          out[j++] = pixels[p];
          out[j++] = pixels[p];
          out[j++] = pixels[p];
          out[j++] = pixels[p + 1];
        case 3:
          out[j++] = pixels[p];
          out[j++] = pixels[p + 1];
          out[j++] = pixels[p + 2];
          out[j++] = 255;
        default:
          out[j++] = pixels[p];
          out[j++] = pixels[p + 1];
          out[j++] = pixels[p + 2];
          out[j++] = pixels[p + 3];
      }
    }
    return out;
  }
}
