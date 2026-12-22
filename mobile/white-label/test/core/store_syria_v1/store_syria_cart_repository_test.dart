import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/common/enums/data_source_enum.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_cart_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/data/reposotories/data_sync_repo.dart';
import 'package:syriapharmacy/features/cart/domain/models/cart_model.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 CART adapter
/// (B03/B04). No network, MockClient. The v1 cart reuses WorkDo
/// `ApiController@{cart_list,addtocart,cart_qty}`, so the fixtures mirror that
/// shape (per-line money as SetNumber strings).
void main() {
  const base = 'https://api.example.test';
  const slug = 'acme';

  late SharedPreferences prefs;
  late DioClient dioClient;
  late DataSyncRepo dataSync;

  setUp(() async {
    SharedPreferences.setMockInitialValues(<String, Object>{
      AppConstants.userLoginToken: 'tok-xyz',
      AppConstants.userId: '7',
    });
    prefs = await SharedPreferences.getInstance();
    dioClient = DioClient(base, Dio(),
        loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
    dataSync = DataSyncRepo(dioClient: dioClient, sharedPreferences: prefs);
  });

  StoreSyriaCartRepository repoWith(http.Client httpClient) =>
      StoreSyriaCartRepository(
        dioClient: dioClient,
        dataSyncRepoInterface: dataSync,
        sharedPreferences: prefs,
        client: StoreSyriaV1Client(
            httpClient: httpClient, apiBaseUrl: base, storeSlug: slug),
      );

  http.Response envelope(int status, Map<String, dynamic> data,
          {String message = ''}) =>
      http.Response(
          jsonEncode({'status': status, 'message': message, 'data': data}), 200,
          headers: {'content-type': 'application/json'});

  // One WorkDo product_list line (per-unit prices as SetNumber strings).
  Map<String, dynamic> workdoLine({
    int cartId = 11,
    int productId = 5,
    int variantId = 0,
    int qty = 2,
    String orig = '100.00',
    String perUnitDiscount = '10.00',
  }) =>
      {
        'cart_id': cartId,
        'product_id': productId,
        'name': 'Aspirin',
        'image': 'cover/a.png',
        'orignal_price': orig,
        'total_orignal_price': (double.parse(orig) * qty).toStringAsFixed(2),
        'per_product_discount_price': perUnitDiscount,
        'discount_price':
            (double.parse(perUnitDiscount) * qty).toStringAsFixed(2),
        'final_price':
            ((double.parse(orig) - double.parse(perUnitDiscount)) * qty)
                .toStringAsFixed(2),
        'qty': qty,
        'variant_id': variantId,
        'variant_name': '',
        'availability': 'available',
      };

  Map<String, dynamic> cartEnvData(List<Map<String, dynamic>> lines) => {
        'product_list': lines,
        'sub_total': '180.00',
        'final_price': '180.00',
        'tax_price': '0.00',
        'cart_total_qty': lines.fold<int>(0, (a, l) => a + (l['qty'] as int)),
      };

  test(
      'getCartList maps the WorkDo product_list into a bare CartModel list with '
      'per-unit server prices parsed to double, and carries the bearer',
      () async {
    late http.Request seen;
    final mock = MockClient((req) async {
      seen = req;
      expect(req.url.path, '/api/v1/$slug/cart');
      return envelope(1, cartEnvData([workdoLine()]), message: 'Cart loaded.');
    });

    final ApiResponseModel res = await repoWith(mock).getCartList();
    expect(res.isSuccess, true);
    expect(seen.headers['authorization'], 'Bearer tok-xyz');

    final list = (res.response!.data as List)
        .map((e) => CartModel.fromJson(e as Map<String, dynamic>))
        .toList();
    expect(list.length, 1);
    final c = list.first;
    expect(c.id, 11);
    expect(c.productId, 5);
    expect(c.quantity, 2);
    expect(c.price, 100.0); // per-unit original
    expect(c.discount, 10.0); // per-unit discount
    expect(c.discountedPrice, 90.0); // per-unit final = 100 - 10
    expect(c.tax, 0.0); // cart-level in WorkDo; see mapping note
    expect(c.isProductAvailable, 1);
    // The client subtotal (sum of per-unit final * qty) reproduces the server's.
    expect(c.discountedPrice! * c.quantity!, 180.0);
  });

  test(
      'add (non-variant) posts product_id + qty with the bearer and no variant',
      () async {
    late Map<String, dynamic> body;
    final mock = MockClient((req) async {
      expect(req.method, 'POST');
      expect(req.url.path, '/api/v1/$slug/cart');
      body = jsonDecode(req.body) as Map<String, dynamic>;
      return envelope(1, {'added': true}, message: 'Added to cart.');
    });

    final res = await repoWith(mock).addToCartListData(
        CartModelBody(productId: 5, quantity: 2),
        const [],
        null,
        0,
        null,
        null);
    expect(res.isSuccess, true);
    expect(body['product_id'], 5);
    expect(body['qty'], 2);
    expect(body.containsKey('variant_id'), false);
    expect(res.response!.data['message'], 'Added to cart.');
  });

  test(
      'add WITH a variant is refused honestly (GAP-V1-09) without a network call',
      () async {
    var called = false;
    final mock = MockClient((req) async {
      called = true;
      return envelope(1, {});
    });
    final res = await repoWith(mock).addToCartListData(
        CartModelBody(productId: 5, quantity: 1, variantKey: 'red-large'),
        const [],
        null,
        0,
        null,
        null);
    expect(res.isSuccess, false);
    expect(called, false);
  });

  test(
      'updateQuantity bridges an absolute change to the matching number of '
      'increase steps, keyed by product_id/variant_id from the list cache',
      () async {
    final qtyCalls = <Map<String, dynamic>>[];
    final mock = MockClient((req) async {
      if (req.url.path == '/api/v1/$slug/cart' && req.method == 'GET') {
        return envelope(
            1, cartEnvData([workdoLine(cartId: 11, productId: 5, qty: 2)]));
      }
      // cart/qty
      qtyCalls.add(jsonDecode(req.body) as Map<String, dynamic>);
      return envelope(1, {'ok': true});
    });

    final repo = repoWith(mock);
    await repo.getCartList(); // populate the write cache
    final res = await repo.updateQuantity(11, 4); // 2 -> 4 = two increases
    expect(res.isSuccess, true);
    expect(qtyCalls.length, 2);
    expect(qtyCalls.first['product_id'], 5);
    expect(qtyCalls.first['variant_id'], 0);
    expect(qtyCalls.first['quantity_type'], 'increase');
    expect(qtyCalls.first['customer_id'], '7');
  });

  test('a quantity goes up and down again, and is refused whole', () async {
    var held = 1; // the store's own row; it has two in stock
    final asked = <String>[];
    final repo = repoWith(MockClient((req) async {
      if (req.method == 'GET') {
        return envelope(1, cartEnvData([workdoLine(cartId: 11, qty: held)]));
      }
      final type = jsonDecode(req.body)['quantity_type'] as String;
      asked.add(type);
      if (type == 'increase' && held == 2) {
        return envelope(0, {'message': 'نفدت الكمية'}, message: 'fail');
      }
      held += type == 'increase' ? 1 : -1;
      return envelope(1, {'ok': true});
    }));
    await repo.getCartList();

    expect((await repo.updateQuantity(11, 2)).isSuccess, true);
    expect((await repo.updateQuantity(11, 1)).isSuccess, true);
    expect(held, 1, reason: 'lowering right after raising reaches the store');

    asked.clear();
    final refused = await repo.updateQuantity(11, 3);
    expect(refused.isSuccess, false);
    expect(refused.error, 'نفدت الكمية'); // not the bare word "fail"
    expect(asked, ['increase', 'increase', 'decrease']);
    expect(held, 1);
  });

  test('every request names the language of the app', () async {
    addTearDown(() => StoreSyriaV1Client.language = null);
    final spoken = <String?>[];
    final repo = repoWith(MockClient((req) async {
      spoken.add(req.headers['Accept-Language']);
      return envelope(1, cartEnvData([workdoLine()]));
    }));
    await repo.getCartList();
    StoreSyriaV1Client.language = () => 'ar';
    await repo.getCartList();
    await repo.delete(11);
    expect(spoken, [null, 'ar', 'ar']);
  });

  test('delete sends quantity_type=remove for the cached line', () async {
    Map<String, dynamic>? removeBody;
    final mock = MockClient((req) async {
      if (req.url.path == '/api/v1/$slug/cart' && req.method == 'GET') {
        return envelope(1, cartEnvData([workdoLine(cartId: 11, productId: 5)]));
      }
      removeBody = jsonDecode(req.body) as Map<String, dynamic>;
      return envelope(1, {'ok': true});
    });

    final repo = repoWith(mock);
    await repo.getCartList();
    final res = await repo.delete(11);
    expect(res.isSuccess, true);
    expect(removeBody!['quantity_type'], 'remove');
    expect(removeBody!['product_id'], 5);
  });

  test(
      'updateQuantity/delete on an unknown cart id ask for a refresh instead of '
      'guessing', () async {
    final mock = MockClient((req) async => envelope(1, {'ok': true}));
    final repo = repoWith(mock); // cache empty, no list read
    final up = await repo.updateQuantity(999, 3);
    final del = await repo.delete(999);
    expect(up.isSuccess, false);
    expect(del.isSuccess, false);
  });

  test('mergeGuestCart is a no-op success (no guest cart on v1, GAP-V1-08)',
      () async {
    final mock = MockClient((req) async => envelope(1, {}));
    final res = await repoWith(mock).mergeGuestCart();
    expect(res.isSuccess, true);
  });

  test('a v1 cart refusal maps to an error response', () async {
    final mock = MockClient((req) async =>
        envelope(0, {'code': 'unauthenticated'}, message: 'Unauthenticated.'));
    final res = await repoWith(mock).getCartList();
    expect(res.isSuccess, false);
    expect(res.response, isNull);
  });

  test(
      'getCartData<Response> returns the mapped list wrapped in the typed '
      'envelope', () async {
    final mock =
        MockClient((req) async => envelope(1, cartEnvData([workdoLine()])));
    final res = await repoWith(mock)
        .getCartData<Response>(source: DataSourceEnum.client);
    expect(res.isSuccess, true);
    expect((res.response!.data as List).length, 1);
  });
}
