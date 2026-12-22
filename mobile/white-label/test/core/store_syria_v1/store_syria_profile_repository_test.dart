import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_profile_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/profile/domain/models/profile_model.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 profile adapter.
///
/// Proves the profile READ translates the api/v1 envelope into the flat body
/// ProfileModel.fromJson reads, and sends the saved bearer token.
void main() {
  const base = 'https://api.example.test';
  const slug = 'acme';

  late SharedPreferences prefs;
  late DioClient dioClient;

  setUp(() async {
    SharedPreferences.setMockInitialValues(
        <String, Object>{'user_login_token': 'tok-123'});
    prefs = await SharedPreferences.getInstance();
    dioClient = DioClient(base, Dio(),
        loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
  });

  StoreSyriaProfileRepository repoWith(http.Client httpClient) =>
      StoreSyriaProfileRepository(
        dioClient: dioClient,
        sharedPreferences: prefs,
        client: StoreSyriaV1Client(
            httpClient: httpClient, apiBaseUrl: base, storeSlug: slug),
      );

  http.Response envelope(int status, Map<String, dynamic> data,
          {String message = '', int httpStatus = 200}) =>
      http.Response(
          jsonEncode({'status': status, 'message': message, 'data': data}),
          httpStatus,
          headers: {'content-type': 'application/json'});

  test(
      'getProfileInfo maps the api/v1 customer onto the flat ProfileModel body + sends the token',
      () async {
    String? sentAuth;
    final mock = MockClient((req) async {
      expect(req.method, 'GET');
      expect(req.url.path, '/api/v1/$slug/profile');
      sentAuth = req.headers['Authorization'];
      return envelope(1, {
        'customer': {
          'id': 5,
          'first_name': 'Sam',
          'last_name': 'Shopper',
          'name': 'Sam Shopper',
          'email': 'sam@example.test',
          'mobile': '0999'
        },
      });
    });

    final res = await repoWith(mock).getProfileInfo();
    expect(res.isSuccess, isTrue);
    final data = res.response!.data as Map;
    expect(data['f_name'], 'Sam');
    expect(data['l_name'], 'Shopper');
    expect(data['phone'], '0999');
    expect(data['email'], 'sam@example.test');
    expect(data['id'], 5);
    expect(sentAuth, 'Bearer tok-123');
  });

  test('getProfileInfo surfaces a refusal as an error', () async {
    final mock = MockClient((req) async => envelope(0, {'code': 'forbidden'},
        message: 'You are not authorized to perform this action.'));
    final res = await repoWith(mock).getProfileInfo();
    expect(res.isSuccess, isFalse);
    expect(res.error.toString(), contains('not authorized'));
  });

  test('updateProfile PUTs name+mobile and synthesises a 200 message response',
      () async {
    Map<String, dynamic>? sentBody;
    String? method;
    final mock = MockClient((req) async {
      method = req.method;
      expect(req.url.path, '/api/v1/$slug/profile');
      sentBody = jsonDecode(req.body) as Map<String, dynamic>;
      return envelope(
          1,
          {
            'customer': {'id': 5}
          },
          message: 'Profile updated.');
    });

    final resp = await repoWith(mock).updateProfile(
        ProfileModel(fName: 'Sam', lName: 'Shopper', phone: '0999'),
        '',
        null,
        'tok-123');

    expect(method, 'PUT');
    expect(sentBody,
        {'first_name': 'Sam', 'last_name': 'Shopper', 'mobile': '0999'});
    expect(resp.statusCode, 200);
    final body = await resp.stream.bytesToString();
    expect((jsonDecode(body) as Map)['message'], 'Profile updated.');
  });

  test(
      'updateProfile surfaces a typed password as unsupported WITHOUT calling the backend',
      () async {
    var called = false;
    final mock = MockClient((req) async {
      called = true;
      return envelope(1, {});
    });

    final resp = await repoWith(mock).updateProfile(
        ProfileModel(fName: 'Sam', lName: 'Shopper', phone: '0999'),
        'newpass',
        null,
        'tok-123');

    expect(called, isFalse,
        reason: 'no v1 password door — must not hit the backend');
    expect(resp.statusCode, 422);
    final body = await resp.stream.bytesToString();
    final first = ((jsonDecode(body) as Map)['errors'] as List).first as Map;
    expect(first['message'].toString().toLowerCase(), contains('password'));
  });

  test(
      'updateProfile maps a refusal onto a non-200 errors body the controller reads',
      () async {
    final mock = MockClient((req) async => envelope(0, {'code': 'validation'},
        message: 'The mobile field is required.'));

    final resp = await repoWith(mock).updateProfile(
        ProfileModel(fName: 'Sam', lName: 'Shopper', phone: ''),
        '',
        null,
        'tok-123');

    expect(resp.statusCode, isNot(200));
    final body = await resp.stream.bytesToString();
    final first = ((jsonDecode(body) as Map)['errors'] as List).first as Map;
    expect(first['message'], contains('mobile'));
  });
}
