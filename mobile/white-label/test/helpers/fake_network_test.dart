import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';

import 'fake_network.dart';

/// The helper is test infrastructure for every network test; pin that it
/// records and parses what it claims to.
void main() {
  Dio dio(FakeNetwork net) =>
      Dio(BaseOptions(baseUrl: 'https://shop.test'))..httpClientAdapter = net;

  test('records method, path, query, headers and body; answers 200 by default',
      () async {
    final net = FakeNetwork();
    final r = await dio(net).post('/a/b',
        queryParameters: {'x': 1},
        data: {'k': 'v'},
        options: Options(headers: {'X-Test': 'yes'}));
    expect(r.statusCode, 200);
    expect(r.data, {'ok': true});
    final sent = net.last('/a/b');
    expect(sent.method, 'POST');
    expect(sent.query, {'x': 1});
    expect(sent.header('x-test'), 'yes');
    expect(sent.bodyText, '{"k":"v"}');
    expect(net.count('/a/b', method: 'GET'), 0);
  });

  test('scripted replies and transport failures', () async {
    final net = FakeNetwork()
      ..reply('/gone', status: 404, json: {'message': 'no'})
      ..failWith('/down', DioExceptionType.connectionError);
    await expectLater(
        dio(net).get('/gone'),
        throwsA(isA<DioException>()
            .having((e) => e.response?.statusCode, 'status', 404)));
    await expectLater(
        dio(net).get('/down'),
        throwsA(isA<DioException>()
            .having((e) => e.type, 'type', DioExceptionType.connectionError)));
  });

  test('held requests wait until released', () async {
    final net = FakeNetwork()..holdPaths.add('/slow');
    var done = false;
    final f = dio(net).get('/slow').then((_) => done = true);
    await Future<void>.delayed(const Duration(milliseconds: 20));
    expect(net.count('/slow'), 1);
    expect(done, isFalse);
    net.release();
    await f;
    expect(done, isTrue);
  });

  test('multipart bodies are parsed into fields and files', () async {
    final net = FakeNetwork();
    final form = FormData.fromMap({
      'name': 'Amal',
      'tag': ['a', 'b'],
    })
      ..files.add(MapEntry(
          'images[]',
          MultipartFile.fromBytes(Uint8List.fromList([1, 2, 3, 13, 10, 4]),
              filename: 'p.jpg')));
    await dio(net).post('/up', data: form);
    final m = net.last('/up').multipart;
    expect(m.fieldMap['name'], 'Amal');
    expect(m.fields.map((e) => e.key), ['name', 'tag', 'tag']);
    expect(m.files.single.field, 'images[]');
    expect(m.files.single.filename, 'p.jpg');
    expect(m.files.single.bytes, [1, 2, 3, 13, 10, 4],
        reason: 'binary content (even CRLF inside it) survives the parser');
  });

  test('a non-multipart body is refused by the multipart reader', () async {
    final net = FakeNetwork();
    await dio(net).post('/json', data: {'a': 1});
    expect(() => net.last('/json').multipart, throwsStateError);
  });
}
