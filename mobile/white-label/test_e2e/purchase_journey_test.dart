// ignore_for_file: invalid_use_of_visible_for_testing_member
import 'dart:convert';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_address_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_auth_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_cart_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_commerce_api.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_order_details_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_order_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_product_details_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_profile_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_search_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_splash_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_wishlist_repository.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/data/reposotories/data_sync_repo.dart';
import 'package:syriapharmacy/features/address/domain/models/address_model.dart';
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';
import 'package:syriapharmacy/features/cart/domain/models/cart_model.dart';
import 'package:syriapharmacy/features/order/domain/models/order_model.dart';
import 'package:syriapharmacy/features/product_details/domain/models/product_details_model.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';
import 'package:syriapharmacy/store_syria/controllers/store_syria_checkout_controller.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// The app's own code against a real Store Syria server: started by
/// `tests/Support/bin/run-customer-app-journey.php`, which makes the shop and
/// afterwards compares its rows with what is written to STORE_SYRIA_SEEN.
void main() {
  String env(String name) =>
      Platform.environment[name] ??
      (throw StateError('$name is not set: run run-customer-app-journey.php'));
  final url = env('STORE_SYRIA_URL');
  final slug = env('STORE_SYRIA_SLUG');
  const email = 'shopper@example.test';

  late SharedPreferences prefs;
  late DioClient dio;
  late StoreSyriaV1Client client;
  late StoreSyriaAuthRepository auth;
  late StoreSyriaCommerceApi api;
  late StoreSyriaCartRepository cart;
  late StoreSyriaCheckoutController checkout;
  final seenOrders = <int>[];
  final seenTotals = <double>[];

  /// The answer of a repository, or the refusal as the reason the test failed.
  dynamic ok(ApiResponseModel answer) {
    expect(answer.isSuccess, true, reason: '${answer.error}');
    return answer.response?.data;
  }

  String refused(ApiResponseModel answer) {
    expect(answer.isSuccess, false, reason: '${answer.response?.data}');
    return '${answer.error}';
  }

  final arabic = matches(RegExp('[\u0621-\u064A]'));

  Future<void> signedIn(dynamic answer) =>
      prefs.setString(AppConstants.userLoginToken, answer['token'] as String);

  Future<List<CartModel>> basket() async => [
        for (final row in ok(await cart.getCartList()) as List)
          CartModel.fromJson(row as Map<String, dynamic>)
      ];

  setUpAll(() async {
    SharedPreferences.setMockInitialValues({});
    prefs = await SharedPreferences.getInstance();
    StoreSyriaV1Client.language = () => 'ar';
    dio = DioClient(url, Dio(),
        loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
    api = StoreSyriaCommerceApi.build(
        sharedPreferences: prefs, apiBaseUrl: url, storeSlug: slug);
    client = api.client;
    auth = StoreSyriaAuthRepository(
        dioClient: dio,
        sharedPreferences: prefs,
        sessionTeardown:
            SessionTeardown(dioClient: dio, sharedPreferences: prefs),
        client: client);
    cart = StoreSyriaCartRepository(
        dioClient: dio,
        dataSyncRepoInterface:
            DataSyncRepo(dioClient: dio, sharedPreferences: prefs),
        sharedPreferences: prefs,
        client: client);
  });

  tearDownAll(() => File(env('STORE_SYRIA_SEEN')).writeAsStringSync(
      jsonEncode({'orders': seenOrders, 'totals': seenTotals})));

  test('the app starts and reads the shop', () async {
    final config = ConfigModel.fromJson(ok(await StoreSyriaSplashRepository(
            dioClient: dio, sharedPreferences: prefs, client: client)
        .getConfig()) as Map<String, dynamic>);
    expect(config.currencyList, isNotEmpty);
  });

  test('a shopper registers, is refused with a wrong password, signs in',
      () async {
    final body = {
      'f_name': 'سامر',
      'l_name': 'الخطيب',
      'email': email,
      'phone': '0999000111',
      'password': 'example-password-1',
    };
    ok(await auth.registration(body));
    expect(refused(await auth.registration(body)), arabic);
    expect(refused(await auth.login(email, 'wrong', 'email')), arabic);
    await signedIn(ok(await auth.login(email, 'example-password-1', 'email')));
    final profile = ok(await StoreSyriaProfileRepository(
            dioClient: dio, sharedPreferences: prefs, client: client)
        .getProfileInfo());
    expect(profile['email'], email);
  });

  late ProductDetailsModel shirt;
  late Map<String, dynamic> black;

  test('products are found, opened and liked, at the taxed price', () async {
    final found = ok(await StoreSyriaSearchRepository(
            dioClient: dio, sharedPreferences: prefs, client: client)
        .getSearchProductList(
            'مصباح', null, null, null, null, null, null, null, 1, 'all'));
    expect((found['products'] as List).single['name'], 'مصباح مكتب');

    final details = StoreSyriaProductDetailsRepository(
        dioClient: dio, sharedPreferences: prefs, client: client);
    final lamp = ProductDetailsModel.fromJson(
        ok(await details.get('lamp')) as Map<String, dynamic>);
    expect(lamp.unitPrice, closeTo(110, .005)); // 100 and a tax of 10%
    expect(lamp.currentStock, 5);

    shirt = ProductDetailsModel.fromJson(
        ok(await details.get('shirt')) as Map<String, dynamic>);
    final options = ((await api.product(shirt.id!)).data['product']
        as Map)['variants'] as List;
    black = options
        .cast<Map<String, dynamic>>()
        .singleWhere((o) => o['variant'] == 'أسود');
    expect(double.parse('${black['final_price']}'), closeTo(61.05, .005));
    expect(black['available'], 2);

    final wishes = StoreSyriaWishlistRepository(
        dioClient: dio, sharedPreferences: prefs, client: client);
    ok(await wishes.add(lamp.id!));
    expect(ok(await wishes.getWishList()) as List, hasLength(1));
    ok(await wishes.delete(lamp.id!));
    expect(ok(await wishes.getWishList()) as List, isEmpty);

    ok(await cart.addToCartListData(
        CartModelBody(productId: lamp.id, quantity: 1), [], [], 0, 0, 0));
  });

  test('an option is added by its own number and its stock is the limit',
      () async {
    final id = black['id'] as int;
    expect(
        (await api.addToCart(productId: shirt.id!, variantId: id, quantity: 1))
            .ok,
        true);
    final lines = await basket();
    expect(lines.map((l) => l.name), ['قميص', 'مصباح مكتب']); // newest first
    final line = lines.first;
    expect(line.discountedPrice, closeTo(61.05, .005));

    expect(refused(await cart.updateQuantity(line.id, 3)), arabic);
    expect((await basket()).first.quantity, 1);
    ok(await cart.updateQuantity(lines.last.id, 2));
    expect((await basket()).last.quantity, 2);
  });

  test('an address is made of the shop\'s places and can be changed', () async {
    final addresses = StoreSyriaAddressRepository(
        dioClient: dio, sharedPreferences: prefs, client: client);
    int first(V1Envelope answer, String key) =>
        ((answer.data[key] as List).first as Map)['id'] as int;
    final country = first(await api.countries(), 'countries');
    final state = first(await api.states(country), 'states');
    final city = first(await api.cities(state), 'cities');

    AddressModel address(String street, {int? id, int? inCity}) => AddressModel(
        id: id,
        contactPersonName: 'سامر الخطيب',
        phone: '0999000111',
        addressType: 'home',
        address: street,
        zip: '1234',
        countryId: country,
        stateId: state,
        cityId: inCity ?? city);
    expect(
        refused(await addresses.add(address('شارع', inCity: 999999))), arabic);
    ok(await addresses.add(address('شارع الحمرا ١٢')));
    AddressModel saved = AddressModel.fromJson(
        (ok(await addresses.getList()) as List).single as Map<String, dynamic>);
    expect([saved.country, saved.city, saved.contactPersonName],
        ['سوريا', 'المزة', 'سامر الخطيب']);
    ok(await addresses.update(
        address('شارع الحمرا ١٤', id: saved.id).toJson(), saved.id!));
    saved = AddressModel.fromJson(
        (ok(await addresses.getList()) as List).single as Map<String, dynamic>);
    expect(saved.address, 'شارع الحمرا ١٤');

    checkout = StoreSyriaCheckoutController(api);
    await checkout.chooseAddress(saved.id);
  });

  test('the order is placed at the total that was shown, once', () async {
    expect(
        checkout.quote!.methods.map((m) => m.charge), unorderedEquals([15, 5]));
    expect(checkout.canPlace, false);
    await checkout.chooseMethod(
        checkout.quote!.methods.singleWhere((m) => m.charge == 15).id);

    expect(await checkout.applyCoupon('NOPE'), false);
    expect(checkout.message, arabic);
    expect(await checkout.applyCoupon('ONCE'), true, reason: checkout.message);
    final quote = checkout.quote!;
    expect(quote.discount, greaterThan(0));
    expect(
        quote.total,
        closeTo(quote.subtotal - quote.discount + quote.shipping + quote.tax,
            .011));

    final placed = await Future.wait(
        [checkout.place('اترك الطلب عند الباب'), checkout.place('')]);
    expect(placed.first, isNotNull, reason: checkout.message);
    expect(placed.last, isNull);
    seenTotals.add(quote.total);
    expect(await basket(), isEmpty);
  });

  late StoreSyriaOrderRepository orders;

  test('the order can be read, and cancelled', () async {
    orders = StoreSyriaOrderRepository(
        dioClient: dio, sharedPreferences: prefs, client: client);
    final page = OrderModel.fromJson(
        ok(await orders.getOrderList(1, 'ongoing')) as Map<String, dynamic>);
    final order = page.orders!.single;
    seenOrders.add(order.id!);
    expect(order.orderAmount, closeTo(seenTotals.single, .005));

    final full = Orders.fromJson(ok(await StoreSyriaOrderDetailsRepository(
            dioClient: dio, sharedPreferences: prefs, client: client)
        .getOrderFromOrderId('${order.id}')) as Map<String, dynamic>);
    expect(full.orderAmount, closeTo(seenTotals.single, .005));
    expect(full.shippingAddressData?.city, 'المزة');
    expect(
        ok(await StoreSyriaOrderDetailsRepository(
                dioClient: dio, sharedPreferences: prefs, client: client)
            .get('${order.id}')) as List,
        hasLength(2));

    ok(await orders.cancelOrder(order.id));
    expect(refused(await orders.cancelOrder(order.id)), arabic);
    final closed = OrderModel.fromJson(
        ok(await orders.getOrderList(1, 'canceled')) as Map<String, dynamic>);
    expect(closed.orders!.single.id, order.id);
  });

  test('a second order: the used coupon is refused, the price moved', () async {
    await api.addToCart(
        productId: shirt.id!, variantId: black['id'] as int, quantity: 1);
    await checkout.refresh();
    await checkout.chooseMethod(
        checkout.quote!.methods.singleWhere((m) => m.charge == 5).id);
    expect(await checkout.applyCoupon('ONCE'), false);
    expect(checkout.message, arabic);

    // The basket grows on another phone after this one showed its total.
    final line = (await basket()).single;
    ok(await cart.updateQuantity(line.id, 2));
    final shown = checkout.quote!.total;
    expect(await checkout.place(''), isNull);
    expect(checkout.message, arabic);
    expect(checkout.quote!.total, greaterThan(shown));

    ok(await cart.updateQuantity(line.id, 1));
    await checkout.refresh();
    expect(await checkout.place(''), isNotNull, reason: checkout.message);
    seenTotals.add(checkout.quote!.total);
    final page = OrderModel.fromJson(
        ok(await orders.getOrderList(1, 'ongoing')) as Map<String, dynamic>);
    seenOrders.add(page.orders!.single.id!);
  });

  test('a forgotten password is replaced with the code from the e-mail',
      () async {
    final wrong = await api.sendResetCode('nobody@example.test');
    expect(wrong.ok, false);
    expect(wrong.message, arabic);
    final sent = await api.sendResetCode(email);
    expect(sent.ok, true, reason: sent.message);

    final log = File(env('STORE_SYRIA_MAIL'));
    final mail = utf8.decode(
        log.readAsBytesSync().sublist(int.parse(env('STORE_SYRIA_MAIL_FROM'))),
        allowMalformed: true);
    final code = RegExp(r'code__text">(\d+)<').allMatches(mail).last[1]!;
    expect(
        (await api.checkResetCode(email, code == '0000' ? '1111' : '0000')).ok,
        false);
    final checked = await api.checkResetCode(email, code);
    expect(checked.ok, true, reason: checked.message);
    final saved = await api.resetPassword(
        email: email,
        resetToken: '${checked.data['reset_token']}',
        password: 'example-password-2');
    expect(saved.ok, true, reason: saved.message);

    refused(await auth.login(email, 'example-password-1', 'email'));
    await signedIn(ok(await auth.login(email, 'example-password-2', 'email')));
    ok(await auth.logout());
    expect((await api.quote()).isUnauthenticated, true);
  });
}
