import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/features/product_details/domain/models/product_details_model.dart';
import 'package:syriapharmacy/features/product_details/widgets/cart_bottom_sheet_widget.dart';
import 'package:syriapharmacy/store_syria/screens/store_syria_address_form_screen.dart';
import 'package:syriapharmacy/store_syria/screens/store_syria_checkout_screen.dart';
import 'package:syriapharmacy/store_syria/screens/store_syria_password_reset_screen.dart';

import '../helpers/store_syria_fake_store.dart';

void main() {
  late FakeStore store;
  setUp(() => store = FakeStore());

  Finder k(String key) => find.byKey(ValueKey(key));
  String total(WidgetTester t) => t.widget<Text>(k('checkout-total')).data!;

  for (final language in ['ar', 'en']) {
    for (final dark in [false, true]) {
      final how = '$language${dark ? '-dark' : ''}';

      testWidgets('checkout, $how', (tester) async {
        await pumpStoreSyria(
            tester, store, (_) => const StoreSyriaCheckoutScreen(),
            language: language, darkMode: dark);
        expect(tester.takeException(), isNull);
        await tester.tap(k('checkout-method-5'));
        await tester.pumpAndSettle();
        expect(total(tester), contains('215'));
        await shoot(tester, 'checkout-$how');
        await tester.drag(find.byType(ListView), const Offset(0, -900));
        await tester.pumpAndSettle();
        await shoot(tester, 'checkout-end-$how');
      });

      testWidgets('product options, $how', (tester) async {
        await pumpStoreSyria(
            tester,
            store,
            (_) => Scaffold(
                body: Align(
                    alignment: Alignment.bottomCenter,
                    child: CartBottomSheetWidget(
                        product: ProductDetailsModel(id: 7), callback: null))),
            language: language,
            darkMode: dark);
        await tester.tap(k('variant-71'));
        await tester.pumpAndSettle();
        await shoot(tester, 'options-$how');
      });

      testWidgets('address form, $how', (tester) async {
        await pumpStoreSyria(
            tester, store, (_) => const StoreSyriaAddressFormScreen(),
            language: language, darkMode: dark);
        await tester.tap(find.byType(InkWell).last);
        await tester.pumpAndSettle();
        await shoot(tester, 'address-$how');
      });

      testWidgets('password reset, $how', (tester) async {
        await pumpStoreSyria(
            tester, store, (_) => const StoreSyriaPasswordResetScreen(),
            language: language, darkMode: dark);
        await shoot(tester, 'reset-$how');
      });
    }
  }

  testWidgets('a coupon refused by the store says why beside its field',
      (tester) async {
    await pumpStoreSyria(
        tester, store, (_) => const StoreSyriaCheckoutScreen());
    await tester.tap(k('checkout-method-5'));
    await tester.pumpAndSettle();
    await tester.dragUntilVisible(
        k('checkout-coupon'), find.byType(ListView), const Offset(0, -200));
    await tester.enterText(k('checkout-coupon'), 'OLD');
    await tester.tap(k('checkout-coupon-apply'));
    await tester.pumpAndSettle();
    expect(find.text('هذه القسيمة منتهية.'), findsOneWidget);
    expect(total(tester), contains('215'));

    await tester.enterText(k('checkout-coupon'), 'SAVE20');
    await tester.tap(k('checkout-coupon-apply'));
    await tester.pumpAndSettle();
    expect(total(tester), contains('195'));
  });

  testWidgets('a shopper without an address is asked for one first',
      (tester) async {
    store.addresses = [];
    await pumpStoreSyria(
        tester, store, (_) => const StoreSyriaCheckoutScreen());
    expect(find.text('أضف عنوان توصيل لعرض خيارات التوصيل والإجمالي.'),
        findsOneWidget);
    await tester.tap(k('checkout-place'));
    await tester.pumpAndSettle();
    expect(store.bodies('POST checkout'), isEmpty);
  });

  testWidgets('no connection offers to try again', (tester) async {
    store.offline = true;
    await pumpStoreSyria(
        tester, store, (_) => const StoreSyriaCheckoutScreen());
    expect(
        find.text('تعذّر الاتصال بالمتجر. تحقّق من اتصالك ثم حاول مرة أخرى.'),
        findsOneWidget);
    store.offline = false;
    await tester.tap(find.byType(TextButton).last);
    await tester.pumpAndSettle();
    expect(k('checkout-total'), findsOneWidget);
  });

  testWidgets('an option has its own price and its own stock', (tester) async {
    await pumpStoreSyria(
        tester,
        store,
        (_) => Scaffold(
            body: CartBottomSheetWidget(
                product: ProductDetailsModel(id: 7), callback: null)));
    // Three options, one of them sold out: nothing is chosen for the shopper.
    await tester.tap(k('sheet-add'));
    await tester.tap(k('variant-73'));
    await tester.pumpAndSettle();
    expect(store.bodies('POST cart'), isEmpty);

    await tester.tap(k('variant-72'));
    await tester.pumpAndSettle();
    for (var i = 0; i < 6; i++) {
      await tester.tap(k('sheet-more'));
      await tester.pump();
    }
    expect(find.text('4'), findsOneWidget, reason: 'four are left');
    await tester.tap(k('variant-71'));
    await tester.pumpAndSettle();
    expect(find.text('2'), findsOneWidget, reason: 'two of this one');
    await tester.tap(k('sheet-add'));
    await tester.pumpAndSettle();
    expect(store.bodies('POST cart'), [
      {'product_id': 7, 'variant_id': 71, 'qty': 2}
    ]);
    expect(find.byType(CartBottomSheetWidget), findsNothing);
  });

  testWidgets('an address is made of places from the store\'s lists',
      (tester) async {
    await pumpStoreSyria(
        tester, store, (_) => const StoreSyriaAddressFormScreen());
    final save = find.text('حفظ');
    await tester.tap(save);
    await tester.pumpAndSettle();
    expect(find.text('هذا الحقل مطلوب'), findsWidgets);
    expect(store.bodies('POST addresses'), isEmpty);

    Future<void> type(String key, String text) =>
        tester.enterText(k('address-$key'), text);
    await type('full_name', 'سامر الخطيب');
    await type('phone_number', '0999000111');
    for (final (field, place) in [
      ('country', 'سوريا'),
      ('state', 'دمشق'),
      ('city', 'المزة')
    ]) {
      await tester.tap(k('address-$field'));
      await tester.pumpAndSettle();
      await tester.tap(find.text(place).last);
      await tester.pumpAndSettle();
    }
    await tester.dragUntilVisible(
        k('address-zip'), find.byType(ListView), const Offset(0, -150));
    await type('address', 'شارع الحمرا ١٢');
    await type('zip', 'A-1234567890');
    await tester.tap(save);
    await tester.pumpAndSettle();
    final sent = store.bodies('POST addresses').single;
    expect([sent['country'], sent['state'], sent['city']], [1, 11, 111]);
    expect(sent['postcode'], '123456789');
    expect(find.byType(StoreSyriaAddressFormScreen), findsNothing);
  });

  testWidgets('a password is reset with the code from the e-mail',
      (tester) async {
    await pumpStoreSyria(
        tester, store, (_) => const StoreSyriaPasswordResetScreen());
    Future<void> go(String label) async {
      await tester.tap(find.text(label));
      await tester.pumpAndSettle();
    }

    await tester.enterText(k('reset-email'), 'sam@example.test');
    await go('إرسال الرمز');
    await tester.enterText(k('reset-reset_code'), '12a34');
    store.answers['POST auth/forgot-password/verify-otp'] =
        FakeStore.no('x', 'الرمز غير مطابق.');
    await go('تأكيد');
    expect(find.text('الرمز غير مطابق.'), findsOneWidget);
    store.answers['POST auth/forgot-password/verify-otp'] =
        FakeStore.yes({'reset_token': 'rt-1'});
    await go('تأكيد');
    await tester.enterText(k('reset-new_password'), 'long-enough');
    await tester.enterText(k('reset-confirm_password'), 'something else');
    await go('حفظ');
    expect(store.bodies('POST auth/forgot-password/reset'), isEmpty);
    await tester.enterText(k('reset-confirm_password'), 'long-enough');
    await go('حفظ');
    expect(store.bodies('POST auth/forgot-password/verify-otp').last,
        {'email': 'sam@example.test', 'otp': '1234'});
    expect(store.bodies('POST auth/forgot-password/reset'), [
      {
        'email': 'sam@example.test',
        'reset_token': 'rt-1',
        'password': 'long-enough'
      }
    ]);
    expect(find.byType(StoreSyriaPasswordResetScreen), findsNothing);
  });
}
