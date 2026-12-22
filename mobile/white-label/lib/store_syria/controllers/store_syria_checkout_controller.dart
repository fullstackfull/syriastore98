import 'package:flutter/foundation.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_commerce_api.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/store_syria/models/store_syria_quote.dart';

enum StoreSyriaCheckoutState { loading, ready, empty, offline, signedOut }

/// The checkout's choices (address, delivery method, coupon) and the store's
/// answer to them. Every change asks the store again; the total is never
/// computed here.
class StoreSyriaCheckoutController extends ChangeNotifier {
  StoreSyriaCheckoutController(this._api);

  final StoreSyriaCommerceApi _api;

  StoreSyriaCheckoutState state = StoreSyriaCheckoutState.loading;
  StoreSyriaQuote? quote;
  int? addressId;
  int? methodId;
  String? coupon;

  /// A quote is on its way: the figures on screen are for the previous choice.
  bool refreshing = false;
  bool placing = false;

  /// The store's own words about the last coupon, method or order.
  String? message;

  int _asked = 0;
  bool _disposed = false;

  bool get canPlace =>
      state == StoreSyriaCheckoutState.ready &&
      !refreshing &&
      !placing &&
      addressId != null &&
      quote!.cashOnDelivery &&
      (!quote!.shippingRequired || quote!.methodId != null);

  Future<void> chooseAddress(int? id) {
    addressId = id;
    return refresh();
  }

  Future<void> chooseMethod(int id) {
    methodId = id;
    return refresh();
  }

  /// True when the store takes the coupon; otherwise [message] says why not,
  /// and the checkout goes on without it.
  Future<bool> applyCoupon(String code) async {
    coupon = code.trim();
    await refresh();
    return coupon != null;
  }

  Future<void> removeCoupon() {
    coupon = null;
    return refresh();
  }

  Future<void> refresh() async {
    final asked = ++_asked;
    refreshing = true;
    message = null;
    _notify();
    V1Envelope answer;
    try {
      answer = await _api.quote(
          addressId: addressId, methodId: methodId, coupon: coupon);
    } on V1TransportException {
      if (asked != _asked) return;
      refreshing = false;
      state = StoreSyriaCheckoutState.offline;
      return _notify();
    }
    if (asked != _asked) return;
    refreshing = false;
    if (!answer.ok) {
      message = answer.message;
      state = switch (answer) {
        V1Envelope(isUnauthenticated: true) =>
          StoreSyriaCheckoutState.signedOut,
        V1Envelope(code: 'cart_empty') => StoreSyriaCheckoutState.empty,
        _ => quote == null
            ? StoreSyriaCheckoutState.offline
            : StoreSyriaCheckoutState.ready,
      };
      return _notify();
    }
    _show(answer.data['quote']);
    state = StoreSyriaCheckoutState.ready;

    if (coupon != null && !quote!.couponAccepted) {
      final why = quote!.couponMessage;
      coupon = null;
      await refresh();
      message = why;
      return _notify();
    }
    // The chosen method does not serve the new address: ask for another one.
    // With a single method there is nothing to choose.
    final only = quote!.methods.length == 1 ? quote!.methods.single.id : null;
    if (quote!.shippingRequired && quote!.methodId == null) {
      final next = only != methodId ? only : null;
      methodId = next;
      if (next != null) return refresh();
    }
    _notify();
  }

  /// The number of the order, or null when it was not placed: [message] then
  /// says why, and the figures are the ones the store answered with.
  Future<String?> place(String note) async {
    if (!canPlace) return null;
    placing = true;
    message = null;
    _notify();
    try {
      final answer = await _api.placeOrder(
        addressId: addressId!,
        methodId: quote!.methodId,
        coupon: coupon,
        note: note.trim(),
        expectedTotal: quote!.total,
      );
      if (answer.ok) return '${answer.data['order_id']}';
      message = answer.message;
      if (answer.isUnauthenticated) state = StoreSyriaCheckoutState.signedOut;
      if (answer.code == 'coupon_refused') coupon = null;
      if (answer.data['quote'] is Map) _show(answer.data['quote']);
      if (answer.code == 'coupon_refused' ||
          answer.code == 'address_not_found') {
        final why = message;
        await refresh();
        message = why;
      }
      return null;
    } on V1TransportException {
      message = null;
      state = StoreSyriaCheckoutState.offline;
      return null;
    } finally {
      placing = false;
      _notify();
    }
  }

  void _show(dynamic json) =>
      quote = StoreSyriaQuote.fromJson((json as Map).cast<String, dynamic>());

  void _notify() {
    if (!_disposed) notifyListeners();
  }

  @override
  void dispose() {
    _disposed = true;
    super.dispose();
  }
}
