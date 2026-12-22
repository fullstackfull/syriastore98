import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_shipping_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/shipping/domain/models/shipping_method_model.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 SHIPPING adapter
/// (B06). No network, MockClient. `shipping-methods` reuses WorkDo
/// `ApiController@delivery_list`, which returns the methods as a top-level array.
void main() {
  const base = 'https://api.example.test';
  const slug = 'acme';

  late SharedPreferences prefs;
  late DioClient dioClient;

  setUp(() async {
    SharedPreferences.setMockInitialValues(
        <String, Object>{AppConstants.userLoginToken: 'tok-xyz'});
    prefs = await SharedPreferences.getInstance();
    dioClient = DioClient(base, Dio(),
        loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
  });

  StoreSyriaShippingRepository repoWith(http.Client httpClient) =>
      StoreSyriaShippingRepository(
        dioClient: dioClient,
        sharedPreferences: prefs,
        client: StoreSyriaV1Client(
            httpClient: httpClient, apiBaseUrl: base, storeSlug: slug),
      );

  // delivery_list returns the methods as a top-level JSON ARRAY in `data`.
  http.Response listEnvelope(List<Map<String, dynamic>> methods) =>
      http.Response(
          jsonEncode({'status': 1, 'message': 'ok', 'data': methods}), 200,
          headers: {'content-type': 'application/json'});

  test(
      'getShippingMethod maps the WorkDo method list (method_name -> title, '
      'string cost) into ShippingMethodModel and carries the bearer', () async {
    late http.Request seen;
    final mock = MockClient((req) async {
      seen = req;
      expect(req.url.path, '/api/v1/$slug/shipping-methods');
      return listEnvelope([
        {'id': 3, 'method_name': 'Standard', 'cost': '15.00', 'zone_id': 1},
        {'id': 4, 'method_name': 'Express', 'cost': '30.00', 'zone_id': 1},
      ]);
    });

    final ApiResponseModel res =
        await repoWith(mock).getShippingMethod(1, 'admin');
    expect(res.isSuccess, true);
    expect(seen.headers['authorization'], 'Bearer tok-xyz');

    final methods = (res.response!.data as List)
        .map((e) => ShippingMethodModel.fromJson(e as Map<String, dynamic>))
        .toList();
    expect(methods.length, 2);
    expect(methods.first.id, 3);
    expect(methods.first.title, 'Standard');
    expect(methods.first.cost, 15.0); // string cost parsed by the model
  });

  test('addShippingMethod is a no-op success (charge is computed at checkout)',
      () async {
    final mock = MockClient((req) async => listEnvelope([]));
    final res = await repoWith(mock).addShippingMethod(3, 'grp-1');
    expect(res.isSuccess, true);
  });

  test('getChosenShippingMethod returns an empty list (no v1 persist)',
      () async {
    final mock = MockClient((req) async => listEnvelope([]));
    final res = await repoWith(mock).getChosenShippingMethod();
    expect(res.isSuccess, true);
    expect(res.response!.data, isEmpty);
  });
}
