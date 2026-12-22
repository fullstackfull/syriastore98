import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'file_tree.dart';

/// CRC-32 (IEEE 802.3), as ZIP stores it.
int crc32(List<int> bytes) {
  var c = 0xffffffff;
  for (final b in bytes) {
    c = _table[(c ^ b) & 0xff] ^ (c >> 8);
  }
  return (c ^ 0xffffffff) & 0xffffffff;
}

final List<int> _table = List<int>.generate(256, (n) {
  var c = n;
  for (var k = 0; k < 8; k++) {
    c = (c & 1) != 0 ? 0xedb88320 ^ (c >> 1) : c >> 1;
  }
  return c;
});

// 1980-01-01 00:00:00, the earliest time ZIP can express, so the archive
// carries no build time.
const int _dosTime = 0;
const int _dosDate = 0x0021;

/// Serialises [tree] as a ZIP archive.
///
/// Deterministic: entries are in sorted path order with a fixed timestamp,
/// no extra fields and fixed permissions (0644, or 0755 for executables), so
/// the same tree always yields the same bytes for a given zlib version. The
/// tree hash recorded in `merchant-export.json`, not the archive bytes, is the
/// identity of an export: another zlib may compress differently.
Uint8List writeZip(FileTree tree) {
  final out = BytesBuilder(copy: false);
  final central = BytesBuilder(copy: false);
  var count = 0;

  void u16(BytesBuilder b, int v) => b.add([v & 0xff, (v >> 8) & 0xff]);
  void u32(BytesBuilder b, int v) =>
      b.add([v & 0xff, (v >> 8) & 0xff, (v >> 16) & 0xff, (v >> 24) & 0xff]);

  for (final path in tree.paths) {
    final file = tree.file(path)!;
    final name = utf8.encode(path);
    if (name.length > 0xffff) {
      throw StateError('path too long for a ZIP entry: $path');
    }
    final data = file.bytes;
    final crc = crc32(data);
    var method = 0;
    List<int> body = data;
    if (data.length > 64) {
      final deflated = ZLibCodec(level: 9, raw: true).encode(data);
      if (deflated.length < data.length) {
        method = 8;
        body = deflated;
      }
    }
    final offset = out.length;
    u32(out, 0x04034b50);
    u16(out, 20); // version needed
    u16(out, 0x0800); // flags: UTF-8 names
    u16(out, method);
    u16(out, _dosTime);
    u16(out, _dosDate);
    u32(out, crc);
    u32(out, body.length);
    u32(out, data.length);
    u16(out, name.length);
    u16(out, 0); // extra length
    out
      ..add(name)
      ..add(body);

    u32(central, 0x02014b50);
    u16(central, (3 << 8) | 20); // made by: Unix, 2.0
    u16(central, 20);
    u16(central, 0x0800);
    u16(central, method);
    u16(central, _dosTime);
    u16(central, _dosDate);
    u32(central, crc);
    u32(central, body.length);
    u32(central, data.length);
    u16(central, name.length);
    u16(central, 0); // extra
    u16(central, 0); // comment
    u16(central, 0); // disk
    u16(central, 0); // internal attributes
    u32(central, (file.executable ? 0x81ed : 0x81a4) << 16);
    u32(central, offset);
    central.add(name);
    count++;
  }
  if (count > 0xffff || out.length > 0xffffffff - central.length) {
    throw StateError('archive too large for plain ZIP');
  }
  final centralOffset = out.length;
  final centralBytes = central.takeBytes();
  out.add(centralBytes);
  u32(out, 0x06054b50);
  u16(out, 0);
  u16(out, 0);
  u16(out, count);
  u16(out, count);
  u32(out, centralBytes.length);
  u32(out, centralOffset);
  u16(out, 0);
  return out.takeBytes();
}
