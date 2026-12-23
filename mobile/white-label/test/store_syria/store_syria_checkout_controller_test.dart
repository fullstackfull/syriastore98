import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/store_syria/controllers/store_syria_checkout_controller.dart';

import '../helpers/store_syria_fake_store.dart';

/// What the checkout asks of the store, and what it does with the answers.
void main() {
  late FakeStore store;
  late StoreSyriaCheckoutController checkout;

  setUp(() async {
    store = FakeStore();
    checkout = StoreSyriaCheckoutController(await store.api());
  });

  test('nothing can be placed before an address and a method are chosen',
      () async {
    await checkout.refresh();
    expect(checkout.canPlace, false);
    await checkout.chooseAddress(2);
    expect(checkout.quote!.methods, hasLength(2));
    expect(checkout.canPlace, false);
    await checkout.chooseMethod(5);
    expect(checkout.canPlace, true);
    expect(checkout.quote!.total, 215);
  });

  test('a single method is chosen by itself; none at all needs no choice',
      () async {
    store.methods = [store.methods.first];
    await checkout.chooseAddress(2);
    expect(checkout.methodId, 5);
    expect(checkout.canPlace, true);

    store.methods = [];
    await checkout.chooseAddress(2);
    expect(checkout.canPlace, true);
  });

  test('the order names the choices and the total that was on screen',
      () async {
    await checkout.chooseAddress(2);
    await checkout.chooseMethod(5);
    expect(await checkout.applyCoupon(' SAVE20 '), true);
    expect(await checkout.place(' اترك الطلب عند الباب '), '9001');
    expect(store.bodies('POST checkout'), [
      {
        'address_id': 2,
        'method_id': 5,
        'coupon_code': 'SAVE20',
        'note': 'اترك الطلب عند الباب',
        'expected_total': 195.0,
        'payment_type': 'cod',
      }
    ]);
  });

  test('a refused coupon is dropped, with the store\'s reason', () async {
    await checkout.chooseAddress(2);
    await checkout.chooseMethod(5);
    expect(await checkout.applyCoupon('OLD'), false);
    expect(checkout.message, 'هذه القسيمة منتهية.');
    expect(checkout.coupon, isNull);
    expect(checkout.quote!.total, 215);
    expect(checkout.canPlace, true);
  });

  test('a changed total is shown and not ordered', () async {
    await checkout.chooseAddress(2);
    await checkout.chooseMethod(5);
    store.subtotal = 300;
    store.answers['POST checkout'] =
        FakeStore.no('total_changed', 'تغيّر الإجمالي.', {
      'quote': store.quote({'address_id': 2, 'method_id': 5})
    });
    expect(await checkout.place(''), isNull);
    expect(checkout.message, 'تغيّر الإجمالي.');
    expect(checkout.quote!.total, 315);
    expect(checkout.canPlace, true);
  });

  test('a lost connection while ordering is said, never repeated by itself',
      () async {
    await checkout.chooseAddress(2);
    await checkout.chooseMethod(5);
    store.offline = true;
    expect(await checkout.place(''), isNull);
    expect(checkout.state, StoreSyriaCheckoutState.offline);
    expect(store.bodies('POST checkout'), isEmpty);
  });

  test('two taps place one order', () async {
    await checkout.chooseAddress(2);
    await checkout.chooseMethod(5);
    final both = await Future.wait([checkout.place(''), checkout.place('')]);
    expect(both, ['9001', null]);
    expect(store.bodies('POST checkout'), hasLength(1));
  });

  test('an empty basket and a missing cash option stop the order', () async {
    store.cash = false;
    await checkout.chooseAddress(2);
    await checkout.chooseMethod(5);
    expect(checkout.canPlace, false);

    store.answers['POST checkout/quote'] =
        FakeStore.no('cart_empty', 'السلة فارغة.');
    await checkout.refresh();
    expect(checkout.state, StoreSyriaCheckoutState.empty);
  });

  test('of two quotes on their way the later one counts', () async {
    await checkout.chooseAddress(2);
    await Future.wait([checkout.chooseMethod(5), checkout.chooseMethod(6)]);
    expect(checkout.quote!.methodId, 6);
    expect(checkout.quote!.total, 200);
  });
}
