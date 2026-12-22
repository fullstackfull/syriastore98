import 'package:syriapharmacy/push_notification/models/notification_body.dart';
import 'package:syriapharmacy/helper/route_healper.dart';

/// Where a notification takes the shopper.
enum NotificationTarget {
  orderDetails,
  wallet,
  inbox,
  productDetails,

  /// The notification list: the target of a `notification` message and the
  /// fallback for a type this version does not know.
  notificationList,

  /// Nothing to open (no notification, or one with no payload at all).
  none,
}

/// The target of [body], with the data the route needs.
///
/// The decision is a pure function so the two paths that need it — a tap while
/// the app runs and a tap that cold-starts the app (NTF-1, OI-023) — cannot
/// drift apart, and so it can be tested without a router.
class NotificationRoute {
  const NotificationRoute(this.target,
      {this.orderId, this.productId, this.slug, this.inboxTab = 1});

  final NotificationTarget target;
  final int? orderId;
  final int? productId;
  final String? slug;

  /// 0 = the delivery man's conversation, 1 = the seller's.
  final int inboxTab;

  static const NotificationRoute nothing =
      NotificationRoute(NotificationTarget.none);

  @override
  bool operator ==(Object other) =>
      other is NotificationRoute &&
      other.target == target &&
      other.orderId == orderId &&
      other.productId == productId &&
      other.slug == slug &&
      other.inboxTab == inboxTab;

  @override
  int get hashCode => Object.hash(target, orderId, productId, slug, inboxTab);

  @override
  String toString() => 'NotificationRoute(${target.name}, order: $orderId, '
      'product: $productId, tab: $inboxTab)';
}

/// What to open for [body]. A payload that names a screen but lacks the id that
/// screen needs falls back to the notification list instead of crashing on a
/// null or an unparsable id, which is what the inline version did.
NotificationRoute routeForNotification(NotificationBody? body) {
  if (body == null) return NotificationRoute.nothing;
  switch (body.type) {
    case 'order':
      final orderId = body.orderId;
      if (orderId == null) break;
      return NotificationRoute(NotificationTarget.orderDetails,
          orderId: orderId);
    case 'wallet':
      return const NotificationRoute(NotificationTarget.wallet);
    case 'chatting':
      return NotificationRoute(NotificationTarget.inbox,
          inboxTab: body.messageKey == 'message_from_delivery_man' ? 0 : 1);
    case 'product_restock_update':
      final productId = int.tryParse(body.productId ?? '');
      if (productId == null) break;
      return NotificationRoute(NotificationTarget.productDetails,
          productId: productId, slug: body.slug);
    case 'notification':
      break;
    default:
      break;
  }
  return const NotificationRoute(NotificationTarget.notificationList);
}

/// Whether a launch has something to resume, and therefore needs the startup
/// work: load the shop configuration, refresh the session, then open the
/// target.
///
/// There are two ways in. A **deep link** arrives as a path in [route]; a
/// **notification tap** arrives as a payload in [body] and leaves [route]
/// null. The startup block used to be guarded by `route != null` alone, so a
/// notification cold start skipped it entirely: the payload was parsed at
/// launch, stored, and then dropped, and the shopper landed on the dashboard
/// instead of the order the notification was about (NTF-1, OI-023).
///
/// Kept beside [routeForNotification] because the two have to agree — work
/// done for a payload that opens nothing is wasted, and a payload that opens
/// something with no work done is the bug.
bool launchNeedsStartupWork(
        {required String? route, required NotificationBody? body}) =>
    route != null ||
    routeForNotification(body).target != NotificationTarget.none;

/// Opens [route] with go_router. Separate from [routeForNotification] so the
/// decision stays testable; [action] differs between a tap while the app runs
/// (replace the current page) and a cold start (replace the splash).
void openNotificationRoute(NotificationRoute route,
    {RouteAction action = RouteAction.pushReplacement}) {
  switch (route.target) {
    case NotificationTarget.none:
      return;
    case NotificationTarget.orderDetails:
      RouterHelper.getOrderDetailsScreenRoute(
          action: action, orderId: route.orderId!, isNotification: true);
    case NotificationTarget.wallet:
      RouterHelper.getWalletRoute(action: action, isBackButtonExist: true);
    case NotificationTarget.inbox:
      RouterHelper.getInboxScreenRoute(
          action: action,
          isBackButtonExist: true,
          fromNotification: true,
          initIndex: route.inboxTab);
    case NotificationTarget.productDetails:
      RouterHelper.getProductDetailsRoute(
          action: action,
          productId: route.productId!,
          slug: route.slug,
          isNotification: true);
    case NotificationTarget.notificationList:
      RouterHelper.getNotificationRoute(action: action, fromNotification: true);
  }
}
