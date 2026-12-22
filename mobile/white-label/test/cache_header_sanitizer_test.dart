import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/data/local/cache_header_sanitizer.dart';

void main() {
  test('the bearer token never reaches the persisted cache row', () {
    final encoded = encodeCacheHeaders(<String, dynamic>{
      'Authorization': 'Bearer 123|super-secret-token',
      'Accept': 'application/json',
      'lang': 'ar',
    });
    expect(encoded, isNot(contains('super-secret-token')));
    expect(encoded, isNot(contains('Bearer')));
    final decoded = jsonDecode(encoded) as Map<String, dynamic>;
    expect(decoded.containsKey('Authorization'), isFalse);
    expect(decoded['Accept'], 'application/json');
    expect(decoded['lang'], 'ar');
  });

  test('credential-bearing headers are dropped whatever their casing', () {
    final decoded = jsonDecode(encodeCacheHeaders(<String, dynamic>{
      'authorization': 'x',
      'AUTHORIZATION': 'x',
      'Cookie': 'sid=abc',
      'set-cookie': 'sid=abc',
      'Proxy-Authorization': 'x',
      'X-Platform': 'android',
    })) as Map<String, dynamic>;
    expect(decoded.keys, ['X-Platform']);
  });

  test('null or empty headers still produce valid JSON', () {
    expect(jsonDecode(encodeCacheHeaders(null)), isEmpty);
    expect(jsonDecode(encodeCacheHeaders(const <String, dynamic>{})), isEmpty);
  });

  test('the input map is not mutated', () {
    final headers = <String, dynamic>{'Authorization': 'Bearer t', 'a': 'b'};
    encodeCacheHeaders(headers);
    expect(headers.containsKey('Authorization'), isTrue);
  });
}
