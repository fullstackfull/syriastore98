/// Store Syria `api/v1` ORDERS: one place that turns a backend order into the
/// bodies `Orders`, `OrderDetailsModel` and `TrackOrderDetailsModel` parse.
///
/// Money is the server's. The lines, coupon, shipping and tax are its recorded
/// figures, and `server_total` is what the shopper pays: the screen prints that
/// figure rather than adding the rows up again.
library;

import 'package:syriapharmacy/data/model/api_response.dart';

import 'store_syria_cart_mapping.dart';
import 'store_syria_v1_client.dart';

/// A refused order call as the error the controllers show. A 401 is the
/// platform saying the session is over; `ApiChecker` ends it on these words.
ApiResponseModel storeSyriaRefusal(V1Envelope env, String fallback) =>
    ApiResponseModel.withError(env.isUnauthenticated
        ? 'Failed to load data - status code: 401'
        : (env.message.isNotEmpty ? env.message : fallback));

/// `orders.delivered_status`, as the platform defines it.
const Map<int, String> _statusKeys = <int, String>{
  0: 'pending',
  1: 'delivered',
  2: 'canceled',
  3: 'returned',
  4: 'confirmed',
  5: 'picked_up',
  6: 'shipped',
  7: 'partially_paid',
  8: 'pre_order',
};

int storeSyriaInt(dynamic v) =>
    v is num ? v.toInt() : (int.tryParse('${v ?? ''}') ?? 0);

/// The app's status word. A code this build does not know is an order still
/// going on, but never `pending`, which is the state a shopper may cancel.
String storeSyriaOrderStatus(dynamic code) =>
    _statusKeys[storeSyriaInt(code)] ?? 'processing';

String storeSyriaPaymentStatus(dynamic v) {
  final word = '${v ?? ''}'.trim().toLowerCase().replaceAll(' ', '_');
  return word.isEmpty ? 'unpaid' : word;
}

String storeSyriaPaymentMethod(dynamic v) {
  final word = '${v ?? ''}'.trim();
  return const {'', 'cod', 'cash_on_delivery'}.contains(word.toLowerCase())
      ? 'cash_on_delivery'
      : word;
}

String? _date(dynamic v) {
  final text = '${v ?? ''}'.trim();
  return DateTime.tryParse(text) == null ? null : text;
}

String? _number(dynamic v) {
  final text = '${v ?? ''}'.trim().replaceFirst('#', '');
  return text.isEmpty ? null : text;
}

/// One row of `GET orders` as an `Orders` body. The row carries the total only;
/// the breakdown belongs to the order's own page.
Map<String, dynamic> storeSyriaOrderRowToLegacy(Map<String, dynamic> row) =>
    <String, dynamic>{
      'id': storeSyriaInt(row['id']),
      'order_number': _number(row['product_order_id']),
      'order_amount': storeSyriaMoney(row['amount']),
      'discount_amount': 0.0,
      'shipping_cost': 0.0,
      'extra_discount': 0.0,
      'order_status': storeSyriaOrderStatus(row['delivered_status']),
      'payment_status': storeSyriaPaymentStatus(row['payment_status']),
      'payment_method': storeSyriaPaymentMethod(row['payment_type']),
      'created_at': _date(row['order_date']),
      'order_details_count': storeSyriaInt(row['items_count']),
      'order_type': 'default_type',
    };

Map<String, dynamic> _summary(Map<String, dynamic> d) => d['summary'] is Map
    ? (d['summary'] as Map).cast<String, dynamic>()
    : const <String, dynamic>{};

Map<String, dynamic>? _address(dynamic v) {
  if (v is! Map) return null;
  final a = v.cast<String, dynamic>();
  String text(String key) => '${a[key] ?? ''}'.trim();
  if (text('address').isEmpty && text('city').isEmpty) return null;
  return <String, dynamic>{
    'contact_person_name': text('name'),
    'address': [text('address'), text('state')]
        .where((part) => part.isNotEmpty)
        .join(', '),
    'city': text('city'),
    'zip': text('post_code'),
    'phone': text('phone'),
    'country': text('country'),
  };
}

/// `POST orders/detail` as an `Orders` body.
Map<String, dynamic> storeSyriaOrderToLegacy(Map<String, dynamic> d) {
  final s = _summary(d);
  final note = '${d['additional_note'] ?? ''}'.trim();
  return <String, dynamic>{
    'id': storeSyriaInt(d['id']),
    'order_number': _number(d['order_id']),
    'customer_id': storeSyriaInt(s['customer_id']),
    'is_guest': storeSyriaInt(d['is_guest']),
    'order_type': s['payment_type'] == 'POS' ? 'POS' : 'default_type',
    'order_status': storeSyriaOrderStatus(d['order_status']),
    'payment_status': storeSyriaPaymentStatus(d['payment_status']),
    'payment_method': storeSyriaPaymentMethod(s['payment_type']),
    'order_amount': storeSyriaMoney(s['total']),
    'server_total': storeSyriaMoneyOrNull(s['total']),
    'discount_amount': storeSyriaMoney(s['coupon_discount']),
    'shipping_cost': storeSyriaMoney(s['shipping']),
    'total_tax_amount': storeSyriaMoney(s['tax']),
    'extra_discount': 0.0,
    'created_at': _date(s['placed_at']),
    'order_note': note.isEmpty ? null : note,
    'shipping_address_data': _address(d['delivery_informations']),
    'billing_address_data': _address(d['billing_informations']),
    'can_cancel': s['can_cancel'] == true,
    // The platform has no such doors for a shopper's app.
    'can_reorder': false,
    'has_invoice': false,
  };
}

/// The order's lines as the list `OrderDetailsModel` parses.
///
/// `orignal_price` is for one unit and `final_price` for the whole line. A line
/// that cost more than its list price (a paid extra) is shown at what was paid.
List<Map<String, dynamic>> storeSyriaOrderLinesToLegacy(
    Map<String, dynamic> d) {
  final status = storeSyriaOrderStatus(d['order_status']);
  final rows = d['product'];
  return (rows is List ? rows : const <dynamic>[]).whereType<Map>().map((row) {
    final line = row.cast<String, dynamic>();
    final qty = storeSyriaInt(line['qty'] ?? line['quantity']);
    final listed = storeSyriaMoney(line['orignal_price']) * qty;
    final paid = storeSyriaMoneyOrNull(line['final_price']) ?? listed;
    final charged = listed > paid ? listed : paid;
    return <String, dynamic>{
      'id': storeSyriaInt(line['product_id']),
      'order_id': storeSyriaInt(d['id']),
      'product_id': storeSyriaInt(line['product_id']),
      'qty': qty,
      'price': qty > 0 ? charged / qty : charged,
      'discount': charged - paid,
      'tax': 0.0,
      'variant': '${line['variant_name'] ?? ''}',
      'delivery_status': status,
      'payment_status': storeSyriaPaymentStatus(d['payment_status']),
      'refund_request': line['return'] == true ? 1 : 0,
      'product_details': <String, dynamic>{
        'id': storeSyriaInt(line['product_id']),
        'name': line['name'],
        'slug': line['slug'],
        'product_type': 'physical',
        'thumbnail_full_url': <String, dynamic>{
          'key': 'cover',
          'path': line['image'],
          'status': 200,
        },
      },
      'order': <String, dynamic>{
        'is_shipping_free': 0,
        'seller_is': 'admin',
        'order_status': status,
        'refer_and_earn_discount': 0,
        'edited_status': 0,
      },
    };
  }).toList();
}

/// The steps an order has passed. A step is done when its date was recorded or
/// when the order's present state lies beyond it; a date is only shown when the
/// platform recorded one.
Map<String, dynamic> storeSyriaTrackingToLegacy(Map<String, dynamic> d) {
  final s = _summary(d);
  final dates = s['dates'] is Map ? s['dates'] as Map : const {};
  final code = storeSyriaInt(d['order_status']);
  // How far each state has come along placed, confirmed, picked, shipped, done.
  final reached = const {4: 1, 5: 2, 6: 3, 1: 4, 3: 4}[code] ?? 0;

  Map<String, dynamic> step(String key, bool done, dynamic date) =>
      <String, dynamic>{
        'key': key,
        'label': key,
        'status': done,
        'date_time': done ? _date(date) : null,
      };

  // A delivery date can be a promise made before the parcel arrived.
  final delivered = code == 1 || code == 3;
  final shipped = reached >= 3 || _date(dates['shipped']) != null;
  final picked = reached >= 2 || shipped || _date(dates['picked']) != null;
  final confirmed = reached >= 1 || picked || _date(dates['confirmed']) != null;

  return <String, dynamic>{
    'is_digital_order': false,
    'history': <String, dynamic>{
      'order_placed': step('order_placed', true, s['placed_at']),
      'order_confirmed': step('confirmed', confirmed, dates['confirmed']),
      'preparing_for_shipment': step('picked_up', picked, dates['picked']),
      'order_is_on_the_way': step('shipped', shipped, dates['shipped']),
      'order_delivered': step('delivered', delivered, dates['delivered']),
      'order_canceled': step('canceled', code == 2, dates['canceled']),
      'order_returned': step('returned', code == 3, dates['returned']),
      'order_failed': step('failed', false, null),
    },
  };
}
