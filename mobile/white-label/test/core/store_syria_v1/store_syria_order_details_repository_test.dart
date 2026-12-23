import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_order_details_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_order_mapping.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/order/domain/models/order_model.dart';
import 'package:syriapharmacy/features/order_details/domain/models/order_details_model.dart';
import 'package:syriapharmacy/features/order_details/domain/models/track_order_details_model.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// The Store Syria one-order adapter. No network: a MockClient answers with the
/// body `Api\V1\OrderController::detail` sends.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  Map<String, dynamic> body({int status = 6}) => {
        'id': 41,
        'order_id': '#17660001',
        'is_guest': 0,
        'order_status': status,
        'payment_status': 'Unpaid',
        'additional_note': null,
        'product': [
          {
            'product_id': 7,
            'name': 'Lamp',
            'slug': 'lamp',
            'image': 'https://shop.test/lamp.png',
            'orignal_price': '1,250.00',
            'final_price': '2000.00',
            'qty': 2,
            'variant_name': 'Red',
            'return': false,
          },
          // A paid extra: the line cost more than its list price.
          {
            'product_id': 8,
            'name': 'Ring',
            'orignal_price': 10,
            'final_price': '25.00',
            'qty': '2'
          },
        ],
        'delivery_informations': {
          'name': 'Alice A', 'address': '1 Rose St', 'state': 'Homs', //
          'city': 'Homs', 'post_code': '100', 'country': 'Syria', 'phone': '09',
        },
        'billing_informations': {'name': ' ', 'address': '', 'city': ''},
        'summary': {
          'customer_id': 5, 'placed_at': '2026-12-19 10:00:00',
          'payment_type': 'cod', //
          'subtotal': 2025, 'coupon_discount': 20, 'shipping': 15.5, 'tax': 0,
          'total': 2020.5,
          'can_cancel': status == 0,
          'dates': {
            'confirmed': null, 'picked': null, 'shipped': '2026-12-20', //
            'delivered': '2026-12-25', 'canceled': null, 'returned': null,
          },
        },
      };

  Future<StoreSyriaOrderDetailsRepository> repo(http.Client client,
      {bool signedIn = true}) async {
    SharedPreferences.setMockInitialValues(
        {if (signedIn) AppConstants.userLoginToken: 'tok-xyz'});
    final prefs = await SharedPreferences.getInstance();
    return StoreSyriaOrderDetailsRepository.build(
      dioClient: DioClient('https://api.example.test', Dio(),
          loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs),
      sharedPreferences: prefs,
      apiBaseUrl: 'https://api.example.test',
      storeSlug: 'acme',
      httpClient: client,
    );
  }

  http.Response ok(Map<String, dynamic> data) =>
      http.Response(jsonEncode({'status': 1, 'message': '', 'data': data}), 200,
          headers: {'content-type': 'application/json'});

  test('the page is read from the signed-in order door', () async {
    final seen = <http.Request>[];
    final r = await repo(MockClient((req) async {
      seen.add(req);
      return ok(body());
    }));

    final lines = ((await r.get('41')).response!.data as List)
        .map((l) => OrderDetailsModel.fromJson(l))
        .toList();
    expect(seen.single.url.path, '/api/v1/acme/orders/detail');
    expect(seen.single.headers['authorization'], 'Bearer tok-xyz');
    expect(jsonDecode(seen.single.body), {'order_id': 41});

    expect(lines.first.productDetails!.name, 'Lamp');
    expect(lines.first.productDetails!.slug, 'lamp');
    expect([lines.first.price, lines.first.qty, lines.first.discount],
        [1250.0, 2, 500.0]);
    expect([lines.last.price, lines.last.qty, lines.last.discount],
        [12.5, 2, 0.0]);
    expect(lines.first.order!.status, 'shipped');

    final order =
        Orders.fromJson((await r.getOrderFromOrderId('41')).response!.data);
    expect(order.id, 41);
    expect(order.displayNumber, '17660001');
    expect(order.customerId, 5);
    expect(order.orderStatus, 'shipped');
    expect(order.paymentStatus, 'unpaid');
    expect(order.paymentMethod, 'cash_on_delivery');
    expect(order.serverTotal, 2020.5);
    expect([order.discountAmount, order.shippingCost, order.totalTaxAmount],
        [20.0, 15.5, 0.0]);
    expect(DateTime.parse(order.createdAt!), DateTime(2026, 12, 19, 10));
    expect(order.shippingAddressData!.address, '1 Rose St, Homs');
    expect(order.billingAddressData, isNull);
    expect([order.canCancel, order.canReorder, order.hasInvoice],
        [false, false, false]);
    expect(order.orderNote, isNull);
  });

  test('a pending order may be cancelled', () {
    expect(Orders.fromJson(storeSyriaOrderToLegacy(body(status: 0))).canCancel,
        true);
  });

  List<bool?> steps(int status) {
    final h = TrackOrderDetailsModel.fromJson(storeSyriaTrackingToLegacy(
            body(status: status)..['summary']['dates'] = {}))
        .history!;
    return [
      h.orderPlaced!.status, h.orderConfirmed!.status,
      h.preparingForShipment!.status, //
      h.orderIsOnTheWay!.status, h.orderDelivered!.status,
      h.orderCanceled!.status, h.orderReturned!.status,
    ];
  }

  test('tracking follows the state the platform records', () {
    const t = true, f = false;
    expect(steps(0), [t, f, f, f, f, f, f]);
    expect(steps(4), [t, t, f, f, f, f, f]);
    expect(steps(5), [t, t, t, f, f, f, f]);
    expect(steps(6), [t, t, t, t, f, f, f]);
    expect(steps(1), [t, t, t, t, t, f, f]);
    expect(steps(2), [t, f, f, f, f, t, f]);
    expect(steps(3), [t, t, t, t, t, f, t]);
  });

  test(
      'only recorded dates are shown, and a promised delivery is not a delivery',
      () async {
    final r = await repo(MockClient((_) async => ok(body())));
    final h = TrackOrderDetailsModel.fromJson(
            (await r.getTrackOrderDetailsId('41')).response!.data)
        .history!;
    expect(h.orderIsOnTheWay!.dateTime, '2026-12-20');
    expect(h.orderConfirmed!.status, true);
    expect(h.orderConfirmed!.dateTime, isNull);
    expect(h.orderDelivered!.status, false);
    expect(h.orderDelivered!.dateTime, isNull);
  });

  test('a refusal is an error; a guest is asked to sign in and nothing is sent',
      () async {
    final refused = await repo(MockClient((_) async => http.Response(
        jsonEncode({'status': 0, 'message': 'Order not found.', 'data': {}}),
        200)));
    expect((await refused.get('41')).error, 'Order not found.');

    final guest = await repo(
        MockClient((_) async => fail('a guest reached the network')),
        signedIn: false);
    expect((await guest.get('41')).isSuccess, false);
    expect((await guest.trackYourOrder('41', '09')).isSuccess, false);
  });
}
