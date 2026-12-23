import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/address/controllers/address_controller.dart';
import 'package:syriapharmacy/features/address/domain/services/address_service_interface.dart';
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';
import 'package:syriapharmacy/features/auth/widgets/session_reset_listener.dart';
import 'package:syriapharmacy/features/cart/controllers/cart_controller.dart';
import 'package:syriapharmacy/features/compare/controllers/compare_controller.dart';
import 'package:syriapharmacy/features/cart/domain/services/cart_service_interface.dart';
import 'package:syriapharmacy/features/checkout/controllers/checkout_controller.dart';
import 'package:syriapharmacy/features/checkout/domain/services/checkout_service_interface.dart';
import 'package:syriapharmacy/features/coupon/controllers/coupon_controller.dart';
import 'package:syriapharmacy/features/coupon/domain/services/coupon_service_interface.dart';
import 'package:syriapharmacy/features/loyaltyPoint/controllers/loyalty_point_controller.dart';
import 'package:syriapharmacy/features/loyaltyPoint/domain/services/loyalty_point_service_interface.dart';
import 'package:syriapharmacy/features/order/controllers/order_controller.dart';
import 'package:syriapharmacy/features/order/domain/services/order_service_interface.dart';
import 'package:syriapharmacy/features/profile/controllers/profile_contrroller.dart';
import 'package:syriapharmacy/features/profile/domain/services/profile_service_interface.dart';
import 'package:syriapharmacy/features/refund/controllers/refund_controller.dart';
import 'package:syriapharmacy/features/refund/domain/services/refund_service_interface.dart';
import 'package:syriapharmacy/features/wallet/controllers/wallet_controller.dart';
import 'package:syriapharmacy/features/wallet/domain/services/wallet_service_interface.dart';
import 'package:syriapharmacy/features/wishlist/controllers/wishlist_controller.dart';
import 'package:syriapharmacy/features/wishlist/domain/services/wishlist_service_interface.dart';
import 'package:syriapharmacy/utill/app_constants.dart';
import 'helpers/session_reset_fakes.dart';
import 'package:syriapharmacy/features/support/controllers/support_ticket_controller.dart';
import 'package:syriapharmacy/features/restock/controllers/restock_controller.dart';
import 'package:syriapharmacy/features/review/controllers/review_controller.dart';
import 'package:syriapharmacy/features/reorder/controllers/re_order_controller.dart';
import 'package:syriapharmacy/features/notification/controllers/notification_controller.dart';
import 'package:syriapharmacy/features/chat/controllers/chat_controller.dart';

// The reset paths touch no service; these fakes only satisfy the constructors.
class _Cart implements CartServiceInterface {
  @override
  dynamic noSuchMethod(Invocation i) => null;
}

class _Address implements AddressServiceInterface {
  @override
  dynamic noSuchMethod(Invocation i) => null;
}

class _Profile implements ProfileServiceInterface {
  @override
  dynamic noSuchMethod(Invocation i) => null;
}

class _Order implements OrderServiceInterface {
  @override
  dynamic noSuchMethod(Invocation i) => null;
}

class _Wish implements WishlistServiceInterface {
  @override
  dynamic noSuchMethod(Invocation i) => null;
}

class _Checkout implements CheckoutServiceInterface {
  @override
  dynamic noSuchMethod(Invocation i) => null;
}

class _Wallet implements WalletServiceInterface {
  @override
  dynamic noSuchMethod(Invocation i) => null;
}

class _Loyalty implements LoyaltyPointServiceInterface {
  @override
  dynamic noSuchMethod(Invocation i) => null;
}

class _Coupon implements CouponServiceInterface {
  @override
  dynamic noSuchMethod(Invocation i) => null;
}

class _Refund implements RefundServiceInterface {
  @override
  dynamic noSuchMethod(Invocation i) => null;
}

void main() {
  group('SessionResetListener', () {
    /// Resolved in `setUp`, not inside a `testWidgets` body: the mock
    /// preference store answers through the platform-channel path, and under a
    /// widget test's fake clock that reply never arrives — the test hangs
    /// instead of failing. `setUp` runs outside that clock.
    late SharedPreferences prefs;

    setUp(() async {
      SharedPreferences.setMockInitialValues(<String, Object>{});
      prefs = await SharedPreferences.getInstance();
    });

    testWidgets('a session end resets every controller that holds user data',
        (tester) async {
      final cart = CartController(cartServiceInterface: _Cart());
      final address = AddressController(addressServiceInterface: _Address());
      final profile = ProfileController(
          profileServiceInterface: _Profile(), sharedPreferences: prefs);
      final order = OrderController(orderServiceInterface: _Order());
      final wish = WishListController(wishlistServiceInterface: _Wish());
      final checkout =
          CheckoutController(checkoutServiceInterface: _Checkout());
      final wallet = WalletController(walletServiceInterface: _Wallet());
      final loyalty =
          LoyaltyPointController(loyaltyPointServiceInterface: _Loyalty());
      final coupon = CouponController(couponRepo: _Coupon());
      final refund = RefundController(refundServiceInterface: _Refund());
      // SEC-9: the rest of the account's own data.
      final chat = ChatController(chatServiceInterface: FakeChatService());
      final review =
          ReviewController(reviewServiceInterface: FakeReviewService());
      final support = SupportTicketController(
          supportTicketServiceInterface: FakeSupportTicketService());
      final reorder =
          ReOrderController(reOrderServiceInterface: FakeReOrderService());
      final notifications = NotificationController(
          notificationServiceInterface: FakeNotificationService());
      // OI-034: the restock and comparison lists are per account too.
      final restock =
          RestockController(restockServiceInterface: FakeRestockService());
      final compare =
          CompareController(compareServiceInterface: FakeCompareService());

      final notified = <String, int>{};
      void watch(String name, ChangeNotifier c) =>
          c.addListener(() => notified[name] = (notified[name] ?? 0) + 1);
      watch('cart', cart);
      watch('address', address);
      watch('profile', profile);
      watch('order', order);
      watch('wishlist', wish);
      watch('wallet', wallet);
      watch('loyalty', loyalty);
      watch('coupon', coupon);
      watch('refund', refund);
      watch('chat', chat);
      watch('review', review);
      watch('support', support);
      watch('reorder', reorder);
      watch('notifications', notifications);
      watch('restock', restock);
      watch('compare', compare);
      checkout.orderNoteController.text = 'leave at the door';

      final events = SessionEvents();
      await tester.pumpWidget(MultiProvider(
        providers: [
          ChangeNotifierProvider.value(value: cart),
          ChangeNotifierProvider.value(value: address),
          ChangeNotifierProvider.value(value: profile),
          ChangeNotifierProvider.value(value: order),
          ChangeNotifierProvider.value(value: wish),
          ChangeNotifierProvider.value(value: checkout),
          ChangeNotifierProvider.value(value: wallet),
          ChangeNotifierProvider.value(value: loyalty),
          ChangeNotifierProvider.value(value: coupon),
          ChangeNotifierProvider.value(value: refund),
          ChangeNotifierProvider.value(value: chat),
          ChangeNotifierProvider.value(value: review),
          ChangeNotifierProvider.value(value: support),
          ChangeNotifierProvider.value(value: reorder),
          ChangeNotifierProvider.value(value: notifications),
          ChangeNotifierProvider.value(value: restock),
          ChangeNotifierProvider.value(value: compare),
        ],
        child: MaterialApp(
          home: SessionResetListener(events: events, child: const SizedBox()),
        ),
      ));

      events.notifyEnded();
      await tester.pump();

      expect(notified.keys.toSet(), {
        'cart', 'address', 'profile', 'order', 'wishlist', //
        'wallet', 'loyalty', 'coupon', 'refund', //
        'chat', 'review', 'support', 'reorder', 'notifications',
        'restock', 'compare',
      });
      expect(checkout.orderNoteController.text, isEmpty,
          reason: 'the previous user\'s order note is gone');
    });

    testWidgets('it stops listening when removed from the tree',
        (tester) async {
      final events = SessionEvents();
      await tester.pumpWidget(MaterialApp(
        home: MultiProvider(
          providers: [
            ChangeNotifierProvider(
                create: (_) => CartController(cartServiceInterface: _Cart())),
            ChangeNotifierProvider(
                create: (_) =>
                    AddressController(addressServiceInterface: _Address())),
            ChangeNotifierProvider(
                create: (_) => ProfileController(
                    profileServiceInterface: _Profile(),
                    sharedPreferences: prefs)),
            ChangeNotifierProvider(
                create: (_) =>
                    OrderController(orderServiceInterface: _Order())),
            ChangeNotifierProvider(
                create: (_) =>
                    WishListController(wishlistServiceInterface: _Wish())),
            ChangeNotifierProvider(
                create: (_) =>
                    CheckoutController(checkoutServiceInterface: _Checkout())),
            ChangeNotifierProvider(
                create: (_) =>
                    WalletController(walletServiceInterface: _Wallet())),
            ChangeNotifierProvider(
                create: (_) => LoyaltyPointController(
                    loyaltyPointServiceInterface: _Loyalty())),
            ChangeNotifierProvider(
                create: (_) => CouponController(couponRepo: _Coupon())),
            ChangeNotifierProvider(
                create: (_) =>
                    RefundController(refundServiceInterface: _Refund())),
          ],
          child: SessionResetListener(events: events, child: const SizedBox()),
        ),
      ));
      await tester.pumpWidget(const MaterialApp(home: SizedBox()));
      events.notifyEnded(); // must not throw "looking up a deactivated widget"
      await tester.pump();
      expect(tester.takeException(), isNull);
    });
  });

  group('SessionTeardown', () {
    Future<(SessionTeardown, DioClient, SharedPreferences, List<String>)>
        build({
      Future<void> Function()? clearLocalCache,
      bool signedIn = true,
    }) async {
      SharedPreferences.setMockInitialValues({
        if (signedIn) AppConstants.userLoginToken: 'tokenAAA',
        AppConstants.guestId: 'guest-1',
        AppConstants.userLogData: '{"email":"a@b.test"}',
      });
      final prefs = await SharedPreferences.getInstance();
      final client = DioClient('https://shop.test', Dio(),
          loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
      final order = <String>[];
      final events = SessionEvents();
      events.ended.listen((_) => order.add('event'));
      final teardown = SessionTeardown(
        dioClient: client,
        sharedPreferences: prefs,
        events: events,
        clearLocalCache: () async {
          // Credentials must already be gone when the (slower, fallible)
          // cache step starts.
          final gone = client.token == null &&
              !prefs.containsKey(AppConstants.userLoginToken);
          order.add(gone ? 'cache' : 'cache-with-credentials-still-set');
          await clearLocalCache?.call();
        },
      );
      return (teardown, client, prefs, order);
    }

    test('credentials go first, then the local cache, then the notification',
        () async {
      final (teardown, client, prefs, order) = await build();
      await teardown.run();
      expect(order, ['cache', 'event']);
      expect(client.token, isNull);
      expect(prefs.containsKey(AppConstants.userLoginToken), isFalse);
      expect(prefs.containsKey(AppConstants.guestId), isFalse);
    });

    test(
        'a failing local cache cannot leave the token in place or stop the notification',
        () async {
      final (teardown, client, prefs, order) =
          await build(clearLocalCache: () async => throw StateError('db'));
      await teardown.run(); // must not throw
      expect(order, ['cache', 'event']);
      expect(client.token, isNull);
      expect(prefs.containsKey(AppConstants.userLoginToken), isFalse);
    });

    test(
        'a 401 while only a guest is browsing wipes nothing but the guest id (legacy behaviour)',
        () async {
      // The 401 handler also runs for failed logins; a guest must not lose
      // their cached catalogue or have screens reset because of that.
      final (teardown, _, prefs, order) = await build(signedIn: false);
      await teardown.run();
      expect(order, isEmpty, reason: 'no cache wipe, no notification');
      expect(prefs.containsKey(AppConstants.guestId), isFalse,
          reason: 'what the old handler did');
    });

    test('the remember-me identifier is kept (it is not a credential)',
        () async {
      final (teardown, _, prefs, _) = await build();
      await teardown.run();
      expect(prefs.getString(AppConstants.userLogData), '{"email":"a@b.test"}');
    });
  });
}
