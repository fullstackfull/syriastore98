import 'dart:convert';

import 'package:flutter/widgets.dart';
import 'package:provider/provider.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/helper/price_converter.dart';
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

  testWidgets(
      'a price is shown in the currency the store charges in, unconverted, '
      'with its own decimals and symbol position', (tester) async {
    Future<String> shown(Map<String, dynamic> currency, double price) async {
      final res = await tester
          .runAsync(() => repoWith(MockClient((req) async => envelope(1, {
                'store': {'id': 3, 'name': 'Acme', 'slug': slug},
                'currency': currency,
                'image_url': '$base/storage/',
              }))).getConfig());
      final cfg = ConfigModel.fromJson(res!.response!.data);
      late String text;
      await tester.pumpWidget(ChangeNotifierProvider<SplashController>.value(
        value: _FixedSplash(cfg),
        child: Builder(builder: (context) {
          text = PriceConverter.convertPrice(context, price);
          expect(PriceConverter.getUnitCurrency(context, price), text);
          return const SizedBox();
        }),
      ));
      return text;
    }

    const kwd = {
      'code': 'KWD', 'name': 'KWD', 'symbol': 'KD', //
      'decimals': 3, 'symbol_position': 'after',
    };
    expect(await shown(kwd, 1234.5), '1,234.500 KD');
    await tester.pumpWidget(const SizedBox());
    // A dollar store used to throw on the missing rate and show a bare number.
    const usd = {
      'code': 'USD', 'name': 'USD', 'symbol': r'$', //
      'decimals': 2, 'symbol_position': 'before',
    };
    expect(await shown(usd, 12.5), r'$12.50');
  });

  test('a config refusal maps to an error response', () async {
    final mock = MockClient((req) async =>
        envelope(0, {'code': 'store_not_found'}, message: 'Store not found.'));
    final res = await repoWith(mock).getConfig();
    expect(res.isSuccess, false);
    expect(res.response, isNull);
  });
}

class _FixedSplash extends SplashController {
  _FixedSplash(this._cfg) : super(splashServiceInterface: null);
  final ConfigModel _cfg;

  @override
  ConfigModel get configModel => _cfg;
  @override
  CurrencyList? get myCurrency => _cfg.currencyList!.single;
  @override
  CurrencyList? get usdCurrency =>
      myCurrency!.code == 'USD' ? myCurrency : null;
}
