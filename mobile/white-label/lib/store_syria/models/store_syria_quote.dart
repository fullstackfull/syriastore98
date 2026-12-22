import 'package:syriapharmacy/core/store_syria_v1/store_syria_cart_mapping.dart';

class StoreSyriaShippingChoice {
  const StoreSyriaShippingChoice(this.id, this.title, this.charge);
  final int id;
  final String title;
  final double charge;
}

/// The store's own figures for the basket (`POST checkout/quote`). Nothing here
/// is worked out in the app.
class StoreSyriaQuote {
  StoreSyriaQuote.fromJson(Map<String, dynamic> json)
      : subtotal = storeSyriaMoney(json['subtotal']),
        discount = storeSyriaMoney(json['discount']),
        shipping = storeSyriaMoney(json['shipping']),
        tax = storeSyriaMoney(json['tax']),
        total = storeSyriaMoney(json['total']),
        addressRequired = json['address_required'] == true,
        shippingRequired = json['shipping_required'] == true,
        methods = [
          for (final m in (json['shipping_methods'] as List? ?? const []))
            StoreSyriaShippingChoice(m['id'] as int, '${m['title'] ?? ''}',
                storeSyriaMoney(m['charge'])),
        ],
        methodId = json['shipping_method_id'] as int?,
        couponCode = (json['coupon'] as Map?)?['code'] as String?,
        couponAccepted = (json['coupon'] as Map?)?['accepted'] == true,
        couponMessage = (json['coupon'] as Map?)?['message'] as String?,
        cashOnDelivery = json['cash_on_delivery'] == true;

  final double subtotal;
  final double discount;
  final double shipping;
  final double tax;
  final double total;
  final bool addressRequired;
  final bool shippingRequired;
  final List<StoreSyriaShippingChoice> methods;
  final int? methodId;
  final String? couponCode;
  final bool couponAccepted;
  final String? couponMessage;
  final bool cashOnDelivery;
}
