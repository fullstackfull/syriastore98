import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_loyalty_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/loyaltyPoint/domain/models/loyalty_point_model.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 LOYALTY adapter
/// (B10). No network, MockClient. loyalty reuses WorkDo
/// `ApiController@loyality_program_json`.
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

  StoreSyriaLoyaltyRepository repoWith(http.Client httpClient) =>
      StoreSyriaLoyaltyRepository(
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

  test('getList maps the balance + reward history into LoyaltyPointModel',
      () async {
    late http.Request seen;
    final mock = MockClient((req) async {
      seen = req;
      expect(req.url.path, '/api/v1/$slug/loyalty');
      return envelope(1, {
        'point': '42.00',
        'reward_history': {
          'current_page': 1,
          'per_page': 10,
          'total': 1,
          'data': [
            {'id': 5, 'total_reward_points': 7, 'created_at': '2026-12-21'},
          ],
        },
      });
    });

    final ApiResponseModel res = await repoWith(mock).getList();
    expect(res.isSuccess, true);
    expect(seen.headers['authorization'], 'Bearer tok-xyz');

    final model = LoyaltyPointModel.fromJson(res.response!.data);
    expect(model.totalLoyaltyPoint, 42); // aggregate balance
    expect(model.loyaltyPointList!.single.credit, 7.0);
    expect(
        model.loyaltyPointList!.single.balance, 0.0); // no per-txn ledger on v1
    expect(model.loyaltyPointList!.single.transactionType, 'order_reward');
  });

  test('an empty/absent loyalty history maps to an empty model, not an error',
      () async {
    final mock = MockClient((req) async =>
        envelope(0, {'code': 'not_found'}, message: 'No loyalty.'));
    final res = await repoWith(mock).getList();
    expect(res.isSuccess, true);
    final model = LoyaltyPointModel.fromJson(res.response!.data);
    expect(model.totalLoyaltyPoint, 0);
    expect(model.loyaltyPointList, isEmpty);
  });

  test('convertPointToCurrency is surfaced as unavailable (no v1 convert door)',
      () async {
    final mock = MockClient((req) async => envelope(1, {}));
    final res = await repoWith(mock).convertPointToCurrency(10);
    expect(res.isSuccess, false);
  });
}
