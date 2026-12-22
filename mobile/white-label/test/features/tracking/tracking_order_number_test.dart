import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_order_mapping.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/order/controllers/order_controller.dart';
import 'package:syriapharmacy/features/order/domain/services/order_service_interface.dart';
import 'package:syriapharmacy/features/order_details/controllers/order_details_controller.dart';
import 'package:syriapharmacy/features/order_details/domain/models/track_order_details_model.dart';
import 'package:syriapharmacy/features/order_details/domain/services/order_details_service_interface.dart';
import 'package:syriapharmacy/features/tracking/screens/tracking_result_screen.dart';
import 'package:syriapharmacy/main.dart' show navigatorKey;
import 'package:syriapharmacy/theme/controllers/theme_controller.dart';

class _Orders implements OrderServiceInterface {
  _Orders(this.order);
  final Map<String, dynamic> order;

  @override
  dynamic noSuchMethod(Invocation call) =>
      Future.value(ApiResponseModel.withSuccess(Response(
          requestOptions: RequestOptions(),
          statusCode: 200,
          data: storeSyriaOrderToLegacy(order))));
}

class _NoDoor implements OrderDetailsServiceInterface {
  @override
  dynamic noSuchMethod(Invocation call) => throw UnimplementedError();
}

class _Tracked extends OrderDetailsController {
  _Tracked() : super(orderDetailsServiceInterface: _NoDoor());

  @override
  TrackOrderDetailsModel get trackOrderDetailsModel =>
      TrackOrderDetailsModel.fromJson(<String, dynamic>{
        'is_digital_order': true,
        'history': {
          for (final step in [
            'order_placed',
            'order_confirmed',
            'preparing_for_shipment',
            'order_is_on_the_way',
            'order_delivered',
            'order_canceled',
            'order_returned',
            'order_failed',
          ])
            step: {'key': step, 'label': step, 'status': false},
        },
      });
}

/// The page is opened with the platform's internal id, which the shopper has
/// never seen. It prints the number that stands on their order.
void main() {
  Future<String> heading(
      WidgetTester tester, Map<String, dynamic> order) async {
    SharedPreferences.setMockInitialValues({});
    final preferences = await SharedPreferences.getInstance();
    await tester.pumpWidget(MultiProvider(
      providers: [
        ChangeNotifierProvider(
            create: (_) =>
                OrderController(orderServiceInterface: _Orders(order))),
        ChangeNotifierProvider<OrderDetailsController>(
            create: (_) => _Tracked()),
        ChangeNotifierProvider(
            create: (_) => ThemeController(sharedPreferences: preferences)),
      ],
      child: MaterialApp(
          navigatorKey: navigatorKey,
          home: const TrackingResultScreen(orderID: '41')),
    ));
    await tester.pump();
    return tester
        .widgetList<RichText>(find.byType(RichText))
        .map((text) => text.text.toPlainText())
        .firstWhere((text) => text.contains('#'));
  }

  testWidgets('the number on the order is shown', (tester) async {
    expect(await heading(tester, {'id': 41, 'order_id': '#17660001'}),
        contains('#17660001'));
  });

  testWidgets("another order's number is not", (tester) async {
    expect(await heading(tester, {'id': 40, 'order_id': '#17660000'}),
        contains('#41'));
  });
}
