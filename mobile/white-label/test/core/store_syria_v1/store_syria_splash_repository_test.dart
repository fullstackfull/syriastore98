import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_splash_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 SPLASH/CONFIG
/// adapter (B08). No network, MockClient. config reuses
/// `BootstrapController@config`; this is the foundational bootstrap + COD
/// payment discovery.
void main() {
  const base = 'https://api.example.test';
  const slug = 'acme';

  late SharedPreferences prefs;
  late DioClient dioClient;

  setUp(() async {
    SharedPreferences.setMockInitialValues(<String, Object>{});
    prefs = await SharedPreferences.getInstance();
    dioClient = DioClient(base, Dio(),
        loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
  });

  StoreSyriaSplashRepository repoWith(http.Client httpClient) =>
      StoreSyriaSplashRepository(
        dioClient: dioClient,
        sharedPreferences: prefs,
        client: StoreSyriaV1Client(
            httpClient: httpClient, apiBaseUrl: base, storeSlug: slug),
      );

  http.Response envelope(int status, Map<String, dynamic> data,
          {String message = ''}) =>
      http.Response(
          jsonEncode({'status': status, 'message': message, 'data': data}), 200,
          headers: {'content-type': 'application/json'});

  test(
      'getConfig maps v1 config into a ConfigModel that parses cleanly, with a '
      'currency_list matching system_default_currency and COD payment discovery',
      () async {
    final mock = MockClient((req) async {
      expect(req.url.path, '/api/v1/$slug/config');
      return envelope(1, {
        'store': {'id': 3, 'name': 'Acme Pharmacy', 'slug': slug},
        'currency': {'code': 'SYP', 'name': 'Syrian Pound'},
        'base_url': '$base/api/v1/$slug',
        'image_url': '$base/storage/',
      });
    });

    final ApiResponseModel res = await repoWith(mock).getConfig();
    expect(res.isSuccess, true);

    final cfg = ConfigModel.fromJson(res.response!.data);
    // The splash controller iterates currencyList! and matches the default — so
    // both must be present and consistent, or splash crashes.
    expect(cfg.currencyList, isNotNull);
    expect(cfg.currencyList!.single.id, cfg.systemDefaultCurrency);
    expect(cfg.currencyList!.single.code, 'SYP');
    // B08 payment discovery: COD on, digital (gateways) off (deferred).
    expect(cfg.cashOnDelivery, true);
    expect(cfg.digitalPayment, false);
    expect(cfg.baseUrls, isNotNull);
  });

  test('a config refusal maps to an error response', () async {
    final mock = MockClient((req) async =>
        envelope(0, {'code': 'store_not_found'}, message: 'Store not found.'));
    final res = await repoWith(mock).getConfig();
    expect(res.isSuccess, false);
    expect(res.response, isNull);
  });
}
