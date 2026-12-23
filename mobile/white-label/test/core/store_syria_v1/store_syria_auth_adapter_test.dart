import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_auth_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 auth adapter.
///
/// Proves the adapter speaks the api/v1 contract and translates its envelope
/// into the flat legacy body the auth controllers parse, with no network, using
/// package:http MockClient. The endpoints exercised match
/// tests/Contract/CustomerApiV1ContractTest on the backend.
void main() {
  const base = 'https://api.example.test';
  const slug = 'acme';

  late SharedPreferences prefs;
  late DioClient dioClient;
  late SessionTeardown teardown;

  setUp(() async {
    SharedPreferences.setMockInitialValues(<String, Object>{});
    prefs = await SharedPreferences.getInstance();
    dioClient = DioClient(base, Dio(),
        loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
    teardown = SessionTeardown(dioClient: dioClient, sharedPreferences: prefs);
  });

  StoreSyriaAuthRepository repoWith(http.Client httpClient) =>
      StoreSyriaAuthRepository(
        dioClient: dioClient,
        sharedPreferences: prefs,
        sessionTeardown: teardown,
        client: StoreSyriaV1Client(
            httpClient: httpClient, apiBaseUrl: base, storeSlug: slug),
      );

  http.Response envelope(int status, Map<String, dynamic> data,
          {String message = '', int httpStatus = 200}) =>
      http.Response(
          jsonEncode({'status': status, 'message': message, 'data': data}),
          httpStatus,
          headers: {'content-type': 'application/json'});

  test('login success translates the api/v1 envelope to the legacy body',
      () async {
    final mock = MockClient((req) async {
      expect(req.method, 'POST');
      expect(req.url.path, '/api/v1/$slug/auth/login');
      expect(jsonDecode(req.body)['email'], 'sam@example.test');
      return envelope(
          1,
          {
            'token': 'tok123',
            'token_type': 'Bearer',
            'customer': {
              'id': 7,
              'email': 'sam@example.test',
              'mobile': '0999'
            },
          },
          message: 'Login successfully.');
    });

    final res =
        await repoWith(mock).login('sam@example.test', 'secret', 'email');
    expect(res.isSuccess, isTrue);
    final data = res.response!.data as Map;
    expect(res.response!.statusCode, 200);
    expect(data['token'], 'tok123');
    expect(data['email'], 'sam@example.test');
    expect(data['phone'], '0999');
    expect(data['is_phone_verified'], true);
    expect(data['is_email_verified'], true);
  });

  test('login refusal (status 0) is surfaced as an error, not a false success',
      () async {
    final mock = MockClient((req) async => envelope(
        0, {'code': 'invalid_credentials'},
        message: 'Invalid login details.'));

    final res =
        await repoWith(mock).login('sam@example.test', 'wrong', 'email');
    expect(res.isSuccess, isFalse);
    expect(res.error.toString(), contains('Invalid login details'));
  });

  test('register maps the legacy body to api/v1 fields and returns a token',
      () async {
    Map<String, dynamic>? sentBody;
    final mock = MockClient((req) async {
      expect(req.url.path, '/api/v1/$slug/auth/register');
      sentBody = jsonDecode(req.body) as Map<String, dynamic>;
      return envelope(
          1,
          {
            'token': 'newtok',
            'customer': {
              'id': 9,
              'email': 'new@example.test',
              'mobile': '0988'
            },
          },
          message: 'Registered successfully.');
    });

    final res = await repoWith(mock).registration({
      'f_name': 'Sam',
      'l_name': 'Shopper',
      'email': 'new@example.test',
      'phone': '0988',
      'password': 'secret123',
    });
    expect(res.isSuccess, isTrue);
    // Legacy 6amMart keys were translated to the api/v1 field names.
    expect(sentBody!['first_name'], 'Sam');
    expect(sentBody!['last_name'], 'Shopper');
    expect(sentBody!['mobile'], '0988');
    expect(sentBody!.containsKey('f_name'), isFalse);
    expect((res.response!.data as Map)['token'], 'newtok');
  });

  test('register surfaces a server refusal as an error', () async {
    final mock = MockClient((req) async => envelope(0, {'code': 'email_taken'},
        message: 'An account already exists for this email address.'));
    final res = await repoWith(mock).registration({
      'f_name': 'A',
      'email': 'dup@example.test',
      'phone': '0',
      'password': 'x'
    });
    expect(res.isSuccess, isFalse);
    expect(res.error.toString(), contains('already exists'));
  });

  test('logout sends the saved bearer token and succeeds', () async {
    await prefs.setString(
        'user_login_token', 'saved-token'); // AppConstants.userLoginToken
    String? sentAuth;
    final mock = MockClient((req) async {
      expect(req.url.path, '/api/v1/$slug/auth/logout');
      sentAuth = req.headers['Authorization'];
      return envelope(1, const {}, message: 'Logged out.');
    });

    final res = await repoWith(mock).logout();
    expect(res.isSuccess, isTrue);
    expect((res.response!.data as Map)['logout'], true);
    // The adapter reads the token via the inherited getUserToken() and sends it.
    expect(sentAuth, 'Bearer saved-token');
  });
}
