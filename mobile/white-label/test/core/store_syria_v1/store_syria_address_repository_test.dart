import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_address_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/address/domain/models/address_model.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 ADDRESS adapter
/// (B07 prerequisite). No network, MockClient. Read + delete map onto
/// `ProfileController@{addresses,deleteAddress}`.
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

  StoreSyriaAddressRepository repoWith(http.Client httpClient) =>
      StoreSyriaAddressRepository(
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
      'getList maps v1 addresses into AddressModel (names null per GAP-V1-03) '
      'and carries the bearer', () async {
    late http.Request seen;
    final mock = MockClient((req) async {
      seen = req;
      expect(req.url.path, '/api/v1/$slug/addresses');
      return envelope(1, {
        'addresses': [
          {
            'id': 2,
            'title': 'Home',
            'address': '12 Main St',
            'country_id': 5,
            'state_id': 9,
            'city_id': 20,
            'postcode': '0100',
            'full_name': 'Sam Shopper',
            'phone': '0999',
            'default_address': 1,
          },
        ],
      });
    });

    final ApiResponseModel res = await repoWith(mock).getList();
    expect(res.isSuccess, true);
    expect(seen.headers['authorization'], 'Bearer tok-xyz');

    final list = (res.response!.data as List)
        .map((e) => AddressModel.fromJson(e as Map<String, dynamic>))
        .toList();
    expect(list.single.id, 2);
    expect(list.single.contactPersonName, 'Sam Shopper');
    expect(list.single.address, '12 Main St');
    expect(list.single.phone, '0999');
    expect(list.single.addressType, 'Home');
    expect(list.single.isBilling, true);
    expect(list.single.country, isNull); // name unavailable on v1 (GAP-V1-03)
  });

  test('delete targets addresses/{id}', () async {
    late Uri seen;
    final mock = MockClient((req) async {
      seen = req.url;
      expect(req.method, 'DELETE');
      return envelope(1, {'removed': true});
    });
    final res = await repoWith(mock).delete(2);
    expect(res.isSuccess, true);
    expect(seen.path, '/api/v1/$slug/addresses/2');
  });

  test(
      'add/update are surfaced as unavailable (GAP-V1-03) without a network call',
      () async {
    var called = false;
    final mock = MockClient((req) async {
      called = true;
      return envelope(1, {});
    });
    final add = await repoWith(mock).add(AddressModel());
    final upd = await repoWith(mock).update(<String, dynamic>{}, 2);
    expect(add.isSuccess, false);
    expect(upd.isSuccess, false);
    expect(called, false);
  });

  test('delivery-restricted lists are empty (no v1 door)', () async {
    final mock = MockClient((req) async => envelope(1, {}));
    final c = await repoWith(mock).getDeliveryRestrictedCountryList();
    final z = await repoWith(mock).getDeliveryRestrictedZipList();
    expect(c.response!.data, isEmpty);
    expect(z.response!.data, isEmpty);
  });
}
