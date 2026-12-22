import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/push_notification/models/notification_body.dart';
import 'package:syriapharmacy/push_notification/notification_routing.dart';

/// One decision for both paths: a tap while the app runs and a tap that cold
/// starts the app (NTF-1, OI-023). The inline version only existed on the
/// running-app path, and it crashed on a payload that named a screen without
/// the id that screen needs.
void main() {
  NotificationRoute route(
          {String? type,
          int? orderId,
          String? productId,
          String? slug,
          String? messageKey}) =>
      routeForNotification(NotificationBody(
          type: type,
          orderId: orderId,
          productId: productId,
          slug: slug,
          messageKey: messageKey));

  test('no notification means nothing to open', () {
    expect(routeForNotification(null), NotificationRoute.nothing);
    expect(routeForNotification(null).target, NotificationTarget.none);
  });

  test('an order notification opens that order', () {
    final r = route(type: 'order', orderId: 4821);
    expect(r.target, NotificationTarget.orderDetails);
    expect(r.orderId, 4821);
  });

  test('an order notification without an id falls back to the list', () {
    expect(route(type: 'order').target, NotificationTarget.notificationList);
  });

  test('a wallet notification opens the wallet', () {
    expect(route(type: 'wallet').target, NotificationTarget.wallet);
  });

  test('a chat notification opens the right inbox tab', () {
    expect(route(type: 'chatting', messageKey: 'message_from_delivery_man'),
        const NotificationRoute(NotificationTarget.inbox, inboxTab: 0));
    expect(
        route(type: 'chatting', messageKey: 'message_from_seller').inboxTab, 1);
    expect(route(type: 'chatting').inboxTab, 1,
        reason: 'the seller by default');
  });

  test('a restock notification opens the product', () {
    final r = route(
        type: 'product_restock_update', productId: '77', slug: 'vitamin-c');
    expect(r.target, NotificationTarget.productDetails);
    expect(r.productId, 77);
    expect(r.slug, 'vitamin-c');
  });

  test('a restock notification with an unusable product id does not crash', () {
    for (final id in <String?>[null, '', 'abc', '12abc', ' ']) {
      expect(route(type: 'product_restock_update', productId: id).target,
          NotificationTarget.notificationList,
          reason: '$id');
    }
  });

  test('a notification of an unknown or missing type opens the list', () {
    for (final type in <String?>[null, '', 'notification', 'something_new']) {
      expect(route(type: type).target, NotificationTarget.notificationList,
          reason: '$type');
    }
  });

  test('the route value compares by content, so the two paths agree', () {
    expect(route(type: 'order', orderId: 1), route(type: 'order', orderId: 1));
    expect(route(type: 'order', orderId: 1),
        isNot(route(type: 'order', orderId: 2)));
    expect(route(type: 'wallet').hashCode, route(type: 'wallet').hashCode);
  });

  /// Session 11, Task E. Deciding the route was only half of NTF-1. The app's
  /// startup work — load the configuration, then open the target — ran inside
  /// `if (widget.route != null)`, and `route` is the **deep link** path.
  /// A notification tap sets `body`, not `route`, so on a notification cold
  /// start that whole block was skipped: the payload was parsed, stored and
  /// then dropped, and the shopper landed on the dashboard instead of the
  /// order the notification was about.
  group('whether a launch has something to resume', () {
    test('a deep link does', () {
      expect(launchNeedsStartupWork(route: '/product/1', body: null), isTrue);
    });

    test('an ordinary launch does not', () {
      expect(launchNeedsStartupWork(route: null, body: null), isFalse);
    });

    test('a notification tap does, for every payload that opens something', () {
      for (final body in <NotificationBody>[
        NotificationBody(type: 'order', orderId: 42),
        NotificationBody(type: 'wallet'),
        NotificationBody(type: 'chatting', messageKey: 'message_from_seller'),
        NotificationBody(type: 'product_restock_update', productId: '7'),
        // Unknown types open the notification list, which is still a target.
        NotificationBody(type: 'something_new'),
      ]) {
        expect(launchNeedsStartupWork(route: null, body: body), isTrue,
            reason: 'payload type ${body.type} resolves to '
                '${routeForNotification(body).target}');
      }
    });

    /// The decision is only useful if `main.dart` asks it. The bug was not in
    /// the decision — it was that the startup block and the splash branch
    /// both tested `widget.route != null` directly, so a notification tap
    /// never reached either. This keeps both on the shared decision.
    test('main.dart asks it, for the startup work and for the splash', () {
      final main = File('lib/main.dart').readAsStringSync();
      expect(main, contains('launchNeedsStartupWork'),
          reason: 'the launch decision must come from one place');
      // Comments may well name the old condition to explain it; the code
      // must not use it.
      final code = main
          .split('\n')
          .where((l) => !l.trimLeft().startsWith('//'))
          .join('\n');
      expect(code, isNot(contains('widget.route != null')),
          reason: 'a notification tap sets widget.body, not widget.route; '
              'gating on the route alone is the bug this group is about');
      // Both uses: the startup work and the splash shown while it runs.
      expect(RegExp(r'_launchNeedsStartupWork').allMatches(main).length,
          greaterThanOrEqualTo(3),
          reason: 'the getter, the startup guard and the splash guard');
    });

    test('it agrees with routeForNotification, which decides what opens', () {
      // The two must not disagree: work done for a payload that opens nothing
      // is wasted, and a payload that opens something with no work done is
      // the bug this group exists for.
      for (final body in <NotificationBody?>[
        null,
        NotificationBody(type: 'order', orderId: 9),
        NotificationBody(type: 'order'), // no id: falls back to the list
      ]) {
        final opens =
            routeForNotification(body).target != NotificationTarget.none;
        expect(launchNeedsStartupWork(route: null, body: body), opens,
            reason: '${body?.type}');
      }
    });
  });
}
