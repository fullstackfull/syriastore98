import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:flutter_test/flutter_test.dart';

import '../../tool/merchant_generator/file_tree.dart';
import '../../tool/merchant_generator/zip_writer.dart';

/// A minimal independent reader (central directory + inflate), so the writer
/// is checked against the format and not against itself.
Map<String, ({Uint8List data, int mode, int crc})> readZip(Uint8List zip) {
  final d = ByteData.sublistView(zip);
  var eocd = zip.length - 22;
  expect(d.getUint32(eocd, Endian.little), 0x06054b50, reason: 'EOCD');
  final count = d.getUint16(eocd + 10, Endian.little);
  var p = d.getUint32(eocd + 16, Endian.little);
  final out = <String, ({Uint8List data, int mode, int crc})>{};
  for (var i = 0; i < count; i++) {
    expect(d.getUint32(p, Endian.little), 0x02014b50);
    final method = d.getUint16(p + 10, Endian.little);
    final crc = d.getUint32(p + 16, Endian.little);
    final csize = d.getUint32(p + 20, Endian.little);
    final usize = d.getUint32(p + 24, Endian.little);
    final nlen = d.getUint16(p + 28, Endian.little);
    final xlen = d.getUint16(p + 30, Endian.little);
    final clen = d.getUint16(p + 32, Endian.little);
    final mode = d.getUint32(p + 38, Endian.little) >> 16;
    final local = d.getUint32(p + 42, Endian.little);
    final name = utf8.decode(zip.sublist(p + 46, p + 46 + nlen));
    expect(d.getUint32(local, Endian.little), 0x04034b50);
    final lname = d.getUint16(local + 26, Endian.little);
    final lextra = d.getUint16(local + 28, Endian.little);
    final start = local + 30 + lname + lextra;
    final raw = zip.sublist(start, start + csize);
    final data = method == 0
        ? Uint8List.fromList(raw)
        : Uint8List.fromList(ZLibCodec(raw: true).decode(raw));
    expect(data.length, usize, reason: name);
    out[name] = (data: data, mode: mode, crc: crc);
    p += 46 + nlen + xlen + clen;
  }
  return out;
}

FileTree sample() => FileTree()
  ..writeText('b/second.txt', 'second ' * 100)
  ..writeText('a.txt', 'tiny')
  ..writeText('run.sh', '#!/bin/sh\necho ok', executable: true)
  ..write('bin/random.dat', List<int>.generate(300, (i) => (i * 37 + 11) & 255))
  ..writeText('arabic/اسم.txt', 'محتوى');

void main() {
  group('crc32', () {
    test('matches the published check value', () {
      expect(crc32(utf8.encode('123456789')), 0xcbf43926);
      expect(crc32(const <int>[]), 0);
    });
  });

  group('writeZip', () {
    test('round-trips every file through an independent reader', () {
      final t = sample();
      final files = readZip(writeZip(t));
      expect(files.keys.toList(), t.paths.toList());
      for (final p in t.paths) {
        expect(files[p]!.data, t.bytes(p), reason: p);
        expect(files[p]!.crc, crc32(t.bytes(p)!), reason: p);
      }
    });

    test('compresses what compresses and stores what does not', () {
      final t = sample();
      final zip = writeZip(t);
      final raw = t.paths.fold<int>(0, (n, p) => n + t.bytes(p)!.length);
      expect(zip.length, lessThan(raw));
    });

    test('stores a file that deflate would only make larger', () {
      var x = 12345;
      final noise = List<int>.generate(200, (_) {
        x = (x * 1103515245 + 12345) & 0x7fffffff;
        return (x >> 16) & 255;
      });
      final zip = writeZip(FileTree()..write('n.bin', noise));
      // local header + name + stored bytes + central header + name + EOCD
      expect(zip.length, 30 + 5 + 200 + 46 + 5 + 22);
      expect(readZip(zip)['n.bin']!.data, noise);
    });

    test('carries the executable bit and nothing else', () {
      final files = readZip(writeZip(sample()));
      expect(files['run.sh']!.mode, 0x81ed);
      expect(files['a.txt']!.mode, 0x81a4);
    });

    test('is byte-identical for equal trees, whatever the insertion order', () {
      final other = FileTree()
        ..writeText('arabic/اسم.txt', 'محتوى')
        ..write('bin/random.dat',
            List<int>.generate(300, (i) => (i * 37 + 11) & 255))
        ..writeText('run.sh', '#!/bin/sh\necho ok', executable: true)
        ..writeText('a.txt', 'tiny')
        ..writeText('b/second.txt', 'second ' * 100);
      expect(writeZip(other), writeZip(sample()));
    });

    test('changes when a file changes', () {
      final t = sample()..writeText('a.txt', 'tinY');
      expect(writeZip(t), isNot(writeZip(sample())));
    });

    test('carries no timestamp other than the fixed 1980 date', () {
      final zip = writeZip(FileTree()..writeText('a.txt', 'x'));
      final d = ByteData.sublistView(zip);
      expect(d.getUint16(10, Endian.little), 0); // DOS time
      expect(d.getUint16(12, Endian.little), 0x0021); // 1980-01-01
    });

    test('an empty tree is a valid empty archive', () {
      expect(readZip(writeZip(FileTree())), isEmpty);
    });

    test('is accepted by python zipfile and unzip -t', () {
      final dir = Directory.systemTemp.createTempSync('zip_check');
      addTearDown(() => dir.deleteSync(recursive: true));
      final f = File('${dir.path}/x.zip')..writeAsBytesSync(writeZip(sample()));
      var checked = false;
      for (final cmd in [
        ['python3', '-I', '-m', 'zipfile', '-t', f.path],
        ['unzip', '-tq', f.path],
      ]) {
        try {
          final r = Process.runSync(cmd.first, cmd.sublist(1));
          expect(r.exitCode, 0, reason: '${cmd.first}: ${r.stdout}${r.stderr}');
          checked = true;
        } on ProcessException {
          // tool not installed: try the next one
        }
      }
      if (!checked) {
        markTestSkipped('neither python3 nor unzip is available');
      }
    });
  });
}
