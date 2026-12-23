/// Phase 07 (Amendment 04) — shared Store Syria `api/v1` CART mapping (B03).
///
/// The v1 cart routes DELEGATE to WorkDo's `ApiController@cart_list`, so the v1
/// cart envelope carries WorkDo's shape — a `{product_list:[...], sub_total,
/// final_price, coupon_info, tax_price, ...}` object whose per-line money values
/// are SetNumber() STRINGS (e.g. "100.00") — NOT the app's 6amMart `CartModel`
/// list. This file is the single, documented field-by-field contract that
/// translates one WorkDo cart line into the legacy `CartModel.fromJson` body the
/// app's cart controller parses (it parses the response `.data` as a bare LIST,
/// one CartModel per element).
///
/// SERVER AUTHORITY: the app displays a subtotal by summing per-line server
/// prices; it is NOT recomputing authoritative money — it is re-displaying the
/// server's own per-line values, and the binding total (with coupon/tax/shipping)
/// is the server's at checkout (`place_order`). Precision is preserved by
/// parsing the server strings straight to double; nothing is rounded here.
///
/// `final_price` is what the store charges for the whole line and
/// `orignal_price` the listed price of one unit. The app's `CartModel` is per
/// unit, so the unit price is `final_price / qty`, and the difference to the
/// listed price (when that is higher) is its discount.
///
/// Tax is inside the store's product prices or on the cart as a whole, never on
/// a line, so the line's `tax` is 0; checkout shows the store's own figure.
library;

/// Parse a WorkDo money value — a SetNumber() string like "100.00", or a raw
/// num — into a double without rounding. Returns null for a genuinely absent
/// value so callers never silently substitute 0 for an unknown.
double? storeSyriaMoneyOrNull(dynamic v) {
  if (v == null) return null;
  if (v is num) return v.toDouble();
  return double.tryParse(v.toString().replaceAll(',', '').trim());
}

double storeSyriaMoney(dynamic v) => storeSyriaMoneyOrNull(v) ?? 0.0;

/// Stands for "nothing limits the quantity" where a legacy model needs a number.
const int storeSyriaNoLimit = 1000000;

/// How many of a v1 product or variant can be bought, as the legacy models
/// count stock.
int storeSyriaStock(Map<String, dynamic> v) {
  if (v['sellable'] == false) return 0;
  if (v['sellable'] == true) return v['available'] as int? ?? storeSyriaNoLimit;
  return int.tryParse('${v['product_stock']}') ?? 0;
}

/// Translate one WorkDo `product_list[]` line into the legacy `CartModel.fromJson`
/// body. Every numeric field the model parses strictly is coerced to the exact
/// type it requires (`price`/`discount`/`tax` -> double via `.toDouble()`;
/// `product_id`/`seller_id`/`quantity` -> int-parseable).
Map<String, dynamic> storeSyriaCartLineToLegacy(Map<String, dynamic> line) {
  final qty = int.tryParse('${line['qty']}') ?? 1;
  final listed = storeSyriaMoney(line['orignal_price']);
  final charged = storeSyriaMoneyOrNull(line['final_price']);
  final unitFinal = charged == null ? listed : charged / (qty > 0 ? qty : 1);
  final unitOriginal = listed > unitFinal ? listed : unitFinal;
  // Half a hundredth is the rounding of a line's total, not a discount.
  final saved = unitOriginal - unitFinal;
  final unitDiscount = saved > 0.005 ? saved : 0.0;

  return <String, dynamic>{
    'id': line['cart_id'],
    'product_id': line['product_id'],
    // WorkDo is single-store; there is no marketplace seller. 0 / 'admin' keeps
    // the app's single grouping bucket without inventing a seller identity.
    'seller_id': 0,
    'seller_is': 'admin',
    'name': line['name'],
    'image': line['image'],
    'thumbnail_full_url': <String, dynamic>{
      'key': 'cover',
      'path': line['image'],
      'status': 200,
    },
    'price': unitFinal + unitDiscount, // per-unit original (double)
    'discounted_price': unitFinal, // per-unit final (double)
    'discount': unitDiscount, // per-unit discount (double)
    'discount_type': 'amount',
    // Cart-level tax in WorkDo (see library note) — not a per-line figure here.
    'tax': 0.0,
    'tax_model': 'exclude',
    'quantity': line['qty'],
    'variant': (line['variant_name'] ?? '').toString(),
    'variant_id': line['variant_id'],
    'is_product_available': line['sellable'] == false ? 0 : 1,
    'slug': line['slug'],
    'product_type': line['product_type'] ?? 'physical',
    // The whole cart is ordered: a line cannot be left out of checkout.
    'is_checked': 1,
    'cart_group_id': 'store',
    // Delivery is chosen and priced at checkout, never per line.
    'shipping_type': 'order_wise',
    'shipping_cost': 0,
    'minimum_order_amount_info': 0,
    'product': <String, dynamic>{
      'minimum_order_qty': 1,
      'total_current_stock':
          line['available'] is int ? line['available'] : storeSyriaNoLimit,
      'thumbnail_full_url': <String, dynamic>{
        'key': 'cover',
        'path': line['image'],
        'status': 200,
      },
    },
  };
}

/// A light reference of a cart line, cached from the list read so the write
/// lifecycle can bridge the app's cart-id-keyed edits onto WorkDo's
/// product_id/variant_id + relative quantity_type contract (GAP-V1-09).
class StoreSyriaCartLineRef {
  StoreSyriaCartLineRef(
      {required this.cartId,
      required this.productId,
      required this.variantId,
      required this.qty});
  final int cartId;
  final int productId;
  final int variantId;

  /// What the basket holds, kept up with every step the store accepts.
  int qty;
}

/// Build the cart-line refs from a WorkDo `product_list`.
List<StoreSyriaCartLineRef> storeSyriaCartRefs(dynamic productList) {
  final rows = productList is List ? productList : const <dynamic>[];
  final refs = <StoreSyriaCartLineRef>[];
  for (final r in rows.whereType<Map>()) {
    final m = r.cast<String, dynamic>();
    final cartId = int.tryParse('${m['cart_id']}');
    final productId = int.tryParse('${m['product_id']}');
    if (cartId == null || productId == null) continue;
    refs.add(StoreSyriaCartLineRef(
      cartId: cartId,
      productId: productId,
      variantId: int.tryParse('${m['variant_id']}') ?? 0,
      qty: int.tryParse('${m['qty']}') ?? 0,
    ));
  }
  return refs;
}
