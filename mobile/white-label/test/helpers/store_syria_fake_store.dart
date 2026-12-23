import 'dart:convert';
import 'dart:io';
import 'dart:ui' as ui;

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get_it/get_it.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_address_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_commerce_api.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/address/controllers/address_controller.dart';
import 'package:syriapharmacy/features/address/domain/services/address_service.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/features/auth/domain/services/auth_service_interface.dart';
import 'package:syriapharmacy/features/cart/controllers/cart_controller.dart';
import 'package:syriapharmacy/features/profile/controllers/profile_contrroller.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/localization/app_localization.dart';
import 'package:syriapharmacy/localization/controllers/localization_controller.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/theme/controllers/theme_controller.dart';
import 'package:syriapharmacy/theme/dark_theme.dart';
import 'package:syriapharmacy/theme/light_theme.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// A store that answers `api/v1/acme/...` in the shapes the server's
/// `CheckoutQuoteTest` pins, and remembers what it was sent.
class FakeStore {
  final sent = <({String call, Map<String, dynamic> body})>[];

  List<Map<String, dynamic>> addresses = [address(2, 'home')];
  List<Map<String, dynamic>> methods = [
    {'id': 5, 'title': 'توصيل سريع', 'charge': '15.00'},
    {'id': 6, 'title': 'استلام من المتجر', 'charge': '0.00'},
  ];
  double subtotal = 200;
  bool cash = true;
  bool offline = false;

  /// The next answers, by call, in place of the usual ones.
  final Map<String, Map<String, dynamic>> answers = {};

  static Map<String, dynamic> address(int id, String title) => {
        'id': id,
        'title': title,
        'full_name': 'سامر الخطيب',
        'phone': '0999000111',
        'address': 'شارع الحمرا ١٢',
        'postcode': 1234,
        'country_id': 1,
        'state_id': 11,
        'city_id': 111,
        'country': 'سوريا',
        'state': 'دمشق',
        'city': 'المزة',
        'default_address': 0,
      };

  static Map<String, dynamic> yes(Map<String, dynamic> data,
          [String message = '']) =>
      {'status': 1, 'message': message, 'data': data};

  static Map<String, dynamic> no(String code, String message,
          [Map<String, dynamic> more = const {}]) =>
      {
        'status': 0,
        'message': message,
        'data': {'code': code, ...more}
      };

  Map<String, dynamic> quote(Map<String, dynamic> asked) {
    final method = methods.where((m) => m['id'] == asked['method_id']);
    final code = asked['coupon_code'];
    final discount = code == 'SAVE20' ? 20.0 : 0.0;
    final shipping =
        method.isEmpty ? 0.0 : double.parse('${method.single['charge']}');
    return {
      'subtotal': '$subtotal',
      'discount': '$discount',
      'shipping': '$shipping',
      'tax': '0',
      'total': '${subtotal - discount + shipping}',
      'address_required': asked['address_id'] == null,
      'shipping_required': asked['address_id'] != null && methods.isNotEmpty,
      'shipping_methods': asked['address_id'] == null ? [] : methods,
      'shipping_method_id': method.isEmpty ? null : asked['method_id'],
      'coupon': code == null
          ? null
          : {
              'code': code,
              'accepted': discount > 0,
              'message': discount > 0 ? '' : 'هذه القسيمة منتهية.',
            },
      'cash_on_delivery': cash,
    };
  }

  Map<String, dynamic> _answer(String call, Map<String, dynamic> body) =>
      switch (call) {
        'GET addresses' => yes({'addresses': addresses}),
        'POST addresses' => () {
            addresses = [...addresses, address(3, '${body['title']}')];
            return yes({'address': addresses.last}, 'تم الحفظ');
          }(),
        'GET geo/countries' => yes({
            'countries': [
              {'id': 1, 'name': 'سوريا'},
              {'id': 2, 'name': 'لبنان'},
            ]
          }),
        'GET geo/states' => yes({
            'states': [
              {'id': 11, 'name': 'دمشق'}
            ]
          }),
        'GET geo/cities' => yes({
            'cities': [
              {'id': 111, 'name': 'المزة'}
            ]
          }),
        'POST checkout/quote' => yes({'quote': quote(body)}),
        'POST checkout' => yes({'order_id': 9001}, 'تم إرسال الطلب'),
        'GET products/7' => yes({
            'product': {
              'id': 7,
              'name': 'مصباح مكتب',
              'variant_product': 1,
              'price': '100.00',
              'final_price': '80.00',
              'available': 4,
              'sellable': true,
              'variants': [
                {
                  'id': 71,
                  'variant': 'أبيض',
                  'price': '100.00',
                  'final_price': '80.00',
                  'available': 2,
                  'sellable': true
                },
                {
                  'id': 72,
                  'variant': 'أسود',
                  'price': '120.00',
                  'final_price': '120.00',
                  'available': 4,
                  'sellable': true
                },
                {
                  'id': 73,
                  'variant': 'أحمر',
                  'price': '90.00',
                  'final_price': '90.00',
                  'available': 0,
                  'sellable': false
                },
              ],
            }
          }),
        _ => yes({}, 'OK'),
      };

  late final http.Client client = MockClient((request) async {
    if (offline) throw const SocketException('no network');
    final path = request.url.path.replaceFirst('/api/v1/acme/', '');
    final call = '${request.method} $path';
    final body = request.body.isEmpty
        ? <String, dynamic>{}
        : jsonDecode(request.body) as Map<String, dynamic>;
    sent.add((call: call, body: body));
    return http.Response(
        jsonEncode(answers.remove(call) ?? _answer(call, body)), 200,
        headers: {'content-type': 'application/json; charset=utf-8'});
  });

  List<Map<String, dynamic>> bodies(String call) => [
        for (final s in sent)
          if (s.call == call) s.body
      ];

  Future<StoreSyriaCommerceApi> api() async {
    SharedPreferences.setMockInitialValues(
        {AppConstants.userLoginToken: 'tok-xyz'});
    return StoreSyriaCommerceApi.build(
        sharedPreferences: await SharedPreferences.getInstance(),
        apiBaseUrl: 'https://shop.example.test',
        storeSlug: 'acme',
        httpClient: client);
  }
}

class _SignedIn implements AuthServiceInterface {
  @override
  bool isLoggedIn() => true;
  @override
  dynamic noSuchMethod(Invocation invocation) => null;
}

class _Cart extends ChangeNotifier implements CartController {
  int reads = 0;
  @override
  dynamic noSuchMethod(Invocation invocation) {
    if (invocation.memberName == #getCartData) {
      reads++;
      return Future.value(ApiResponseModel.withError('not asked in this test'));
    }
    return null;
  }
}

/// Shows [screen] over a home page, as the app would, against [store].
Future<void> pumpStoreSyria(
  WidgetTester tester,
  FakeStore store,
  Widget Function(BuildContext) screen, {
  String language = 'ar',
  bool darkMode = false,
}) async {
  tester.view.physicalSize = const Size(780, 1688);
  tester.view.devicePixelRatio = 2;
  addTearDown(tester.view.reset);
  addTearDown(GetIt.instance.reset);
  rootBundle.clear(); // a file cached by an earlier test never arrives here

  final api = await store.api();
  GetIt.instance.registerSingleton<StoreSyriaCommerceApi>(api);
  final prefs = api.sharedPreferences;
  await prefs.setString(
      AppConstants.themeModePreference, darkMode ? 'dark' : 'light');
  final dio = DioClient('https://shop.example.test', Dio(),
      loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
  await tester.runAsync(() async {
    for (final family in ['Tajawal', 'IBM_Plex_Sans_Arabic']) {
      final loader = FontLoader(family);
      for (final f in Directory('assets/fonts/$family').listSync()) {
        if (f.path.endsWith('.ttf')) {
          loader.addFont(File(f.path).readAsBytes().then(ByteData.sublistView));
        }
      }
      await loader.load();
    }
  });
  if (Platform.environment['STORE_SYRIA_SHOTS'] != null) {
    // Only for the pictures: real icons in place of the test's empty boxes.
    final icons = File('${Platform.environment['FLUTTER_ROOT']}/bin/cache/'
        'artifacts/material_fonts/MaterialIcons-Regular.otf');
    await tester.runAsync(() => (FontLoader('MaterialIcons')
          ..addFont(
              Future.value(ByteData.sublistView(icons.readAsBytesSync()))))
        .load());
  }
  await tester.pumpWidget(MultiProvider(
    providers: [
      ChangeNotifierProvider(
          create: (_) => SplashController(splashServiceInterface: null)),
      ChangeNotifierProvider(
          create: (_) => AuthController(authServiceInterface: _SignedIn())),
      ChangeNotifierProvider(
          create: (_) => ThemeController(sharedPreferences: prefs)),
      ChangeNotifierProvider(
          create: (_) => LocalizationController(
              sharedPreferences: prefs, dioClient: null)),
      ChangeNotifierProvider(
          create: (_) => ProfileController(
              profileServiceInterface: null, sharedPreferences: prefs)),
      ChangeNotifierProvider<CartController>(create: (_) => _Cart()),
      ChangeNotifierProvider(
          create: (_) => AddressController(
              addressServiceInterface: AddressService(
                  addressRepoInterface: StoreSyriaAddressRepository(
                      dioClient: dio,
                      sharedPreferences: prefs,
                      client: api.client)))),
    ],
    child: RepaintBoundary(
      key: const ValueKey('shot'),
      child: MaterialApp(
        navigatorKey: navigatorKey,
        debugShowCheckedModeBanner: false,
        theme: darkMode ? dark() : light(),
        locale: Locale(language),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: const [
          AppLocalization.delegate,
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        home: const Scaffold(body: SizedBox()),
      ),
    ),
  ));
  // The language file is read from disk before the first page is built.
  for (var i = 0; i < 50 && navigatorKey.currentState == null; i++) {
    await tester
        .runAsync(() => Future<void>.delayed(const Duration(milliseconds: 20)));
    await tester.pump();
  }
  navigatorKey.currentState!.push(MaterialPageRoute<void>(builder: screen));
  await tester.pumpAndSettle();
}

/// Writes what is on screen to STORE_SYRIA_SHOTS/[name].png, for a person to
/// look at; does nothing when that is not set.
Future<void> shoot(WidgetTester tester, String name) async {
  final folder = Platform.environment['STORE_SYRIA_SHOTS'];
  if (folder == null) return;
  final boundary = tester
      .renderObject<RenderRepaintBoundary>(find.byKey(const ValueKey('shot')));
  await tester.runAsync(() async {
    final image = await boundary.toImage(pixelRatio: 2);
    final png = await image.toByteData(format: ui.ImageByteFormat.png);
    File('$folder/$name.png').writeAsBytesSync(png!.buffer.asUint8List());
  });
}
