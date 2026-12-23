import 'dart:convert';
import 'dart:typed_data';

/// SHA-256 in pure Dart (FIPS 180-4), for the hashed legacy-identity denylist
/// and the export manifest. It has no dependency, so the command-line tools
/// and the generator can use it without adding a package.
///
/// This is an integrity / fingerprint primitive, not a place for secrets.
String sha256Hex(List<int> bytes) {
  final out = _digest(bytes);
  final b = StringBuffer();
  for (final word in out) {
    b.write(word.toRadixString(16).padLeft(8, '0'));
  }
  return b.toString();
}

/// SHA-256 of the UTF-8 encoding of [text].
String sha256OfString(String text) => sha256Hex(utf8.encode(text));

/// The first 32 bits of the SHA-256 of the UTF-8 encoding of [text], as a
/// non-negative integer (the first eight hex digits of [sha256OfString]).
///
/// It exists for the denylist scanner, which asks "is this candidate possibly
/// one of the entries?" millions of times: a text of up to 55 bytes that is
/// ASCII is hashed in one block, in preallocated buffers, with no encoding,
/// no padding copy and no hex string. Anything else takes the general path.
/// Not re-entrant (it shares its buffers), which is fine for one isolate.
int sha256Prefix32(String text) {
  final n = text.length;
  if (n <= 55) {
    final block = _blockBytes;
    var ascii = true;
    for (var i = 0; i < n; i++) {
      final u = text.codeUnitAt(i);
      if (u >= 0x80) {
        ascii = false;
        break;
      }
      block[i] = u;
    }
    if (ascii) {
      block[n] = 0x80;
      for (var i = n + 1; i < 62; i++) {
        block[i] = 0;
      }
      final bits = n * 8;
      block[62] = bits >> 8;
      block[63] = bits & 0xff;
      final state = _state;
      for (var i = 0; i < 8; i++) {
        state[i] = _initial[i];
      }
      _processBlock(state, _blockView, 0);
      return state[0];
    }
  }
  return _digest(utf8.encode(text))[0];
}

final Uint32List _k = Uint32List.fromList(<int>[
  0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, //
  0x923f82a4, 0xab1c5ed5, 0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3,
  0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174, 0xe49b69c1, 0xefbe4786,
  0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
  0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147,
  0x06ca6351, 0x14292967, 0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13,
  0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b,
  0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
  0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a,
  0x5b9cca4f, 0x682e6ff3, 0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208,
  0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
]);

final Uint32List _initial = Uint32List.fromList(<int>[
  0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, //
  0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19,
]);

final Uint8List _blockBytes = Uint8List(64);
final ByteData _blockView = ByteData.view(_blockBytes.buffer);
final Uint32List _state = Uint32List(8);
final Uint32List _w = Uint32List(64);

/// Compresses the 64-byte block at [offset] of [data] into [h] (eight words).
void _processBlock(Uint32List h, ByteData data, int offset) {
  final w = _w;
  final k = _k;
  for (var i = 0; i < 16; i++) {
    w[i] = data.getUint32(offset + i * 4);
  }
  for (var i = 16; i < 64; i++) {
    final x = w[i - 15];
    final y = w[i - 2];
    final s0 = (((x >> 7) | (x << 25)) ^ ((x >> 18) | (x << 14)) ^ (x >> 3)) &
        0xffffffff;
    final s1 = (((y >> 17) | (y << 15)) ^ ((y >> 19) | (y << 13)) ^ (y >> 10)) &
        0xffffffff;
    w[i] = w[i - 16] + s0 + w[i - 7] + s1;
  }
  var a = h[0], b = h[1], c = h[2], d = h[3];
  var e = h[4], f = h[5], g = h[6], hh = h[7];
  for (var i = 0; i < 64; i++) {
    final s1 = (((e >> 6) | (e << 26)) ^
            ((e >> 11) | (e << 21)) ^
            ((e >> 25) | (e << 7))) &
        0xffffffff;
    final ch = (e & f) ^ ((~e & 0xffffffff) & g);
    final t1 = (hh + s1 + ch + k[i] + w[i]) & 0xffffffff;
    final s0 = (((a >> 2) | (a << 30)) ^
            ((a >> 13) | (a << 19)) ^
            ((a >> 22) | (a << 10))) &
        0xffffffff;
    final maj = (a & b) ^ (a & c) ^ (b & c);
    final t2 = (s0 + maj) & 0xffffffff;
    hh = g;
    g = f;
    f = e;
    e = (d + t1) & 0xffffffff;
    d = c;
    c = b;
    b = a;
    a = (t1 + t2) & 0xffffffff;
  }
  h[0] += a;
  h[1] += b;
  h[2] += c;
  h[3] += d;
  h[4] += e;
  h[5] += f;
  h[6] += g;
  h[7] += hh;
}

List<int> _digest(List<int> message) {
  final length = message.length;
  // message || 0x80 || zeros || 64-bit big-endian bit length, to a multiple of 64
  final padded = ((length + 9 + 63) ~/ 64) * 64;
  final data = Uint8List(padded)..setRange(0, length, message);
  data[length] = 0x80;
  final bitLength = length * 8;
  for (var i = 0; i < 8; i++) {
    data[padded - 1 - i] = (bitLength >> (8 * i)) & 0xff;
  }
  final view = ByteData.view(data.buffer);
  final h = Uint32List.fromList(_initial);
  for (var offset = 0; offset < padded; offset += 64) {
    _processBlock(h, view, offset);
  }
  return h;
}
