import 'dart:async';

import 'package:flutter/widgets.dart';
import 'package:provider/provider.dart';
import 'package:syriapharmacy/features/address/controllers/address_controller.dart';
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';
import 'package:syriapharmacy/features/cart/controllers/cart_controller.dart';
import 'package:syriapharmacy/features/checkout/controllers/checkout_controller.dart';
import 'package:syriapharmacy/features/coupon/controllers/coupon_controller.dart';
import 'package:syriapharmacy/features/loyaltyPoint/controllers/loyalty_point_controller.dart';
import 'package:syriapharmacy/features/order/controllers/order_controller.dart';
import 'package:syriapharmacy/features/profile/controllers/profile_contrroller.dart';
import 'package:syriapharmacy/features/refund/controllers/refund_controller.dart';
import 'package:syriapharmacy/features/wallet/controllers/wallet_controller.dart';
import 'package:syriapharmacy/features/wishlist/controllers/wishlist_controller.dart';
import 'package:syriapharmacy/features/support/controllers/support_ticket_controller.dart';
import 'package:syriapharmacy/features/review/controllers/review_controller.dart';
import 'package:syriapharmacy/features/reorder/controllers/re_order_controller.dart';
import 'package:syriapharmacy/features/notification/controllers/notification_controller.dart';
import 'package:syriapharmacy/features/chat/controllers/chat_controller.dart';
import 'package:syriapharmacy/features/compare/controllers/compare_controller.dart';
import 'package:syriapharmacy/features/restock/controllers/restock_controller.dart';

/// Resets the controllers that hold the previous user's data whenever a
/// session ends, whichever path ended it (logout button, 401, account
/// deletion; the "block" push too, in every build since C-0048). Before this, only the two logout buttons reset a few of
/// them, so a 401 left the previous user's cart, profile and orders in memory.
///
/// Place it below the `MultiProvider` that provides these controllers.
/// Chat, review, support tickets and re-order are in the list below — this
/// comment said they were not, while the same file imported and reset them.
/// What is still missing is the restock and compare controllers' in-memory
/// state; the restock *subscriptions* are released by the teardown (OI-034).
class SessionResetListener extends StatefulWidget {
  const SessionResetListener({
    super.key,
    required this.events,
    required this.child,
  });

  final SessionEvents events;
  final Widget child;

  @override
  State<SessionResetListener> createState() => _SessionResetListenerState();
}

class _SessionResetListenerState extends State<SessionResetListener> {
  StreamSubscription<void>? _subscription;

  @override
  void initState() {
    super.initState();
    _subscription = widget.events.ended.listen((_) => _reset());
  }

  @override
  void didUpdateWidget(SessionResetListener oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (!identical(oldWidget.events, widget.events)) {
      _subscription?.cancel();
      _subscription = widget.events.ended.listen((_) => _reset());
    }
  }

  @override
  void dispose() {
    _subscription?.cancel();
    super.dispose();
  }

  void _reset() {
    if (!mounted) return;
    // One failing reset must not stop the others.
    void safely(void Function() reset) {
      try {
        reset();
      } catch (_) {}
    }

    safely(() => context.read<CartController>().resetCartList());
    safely(() => context.read<AddressController>().resetAddressList());
    safely(() => context.read<ProfileController>().clearProfileData());
    safely(() => context.read<OrderController>().resetOrderList());
    safely(() => context.read<WishListController>().emptyWishList());
    safely(() => context.read<CheckoutController>().clearData());
    safely(() => context.read<WalletController>().resetForNewSession());
    safely(() => context.read<LoyaltyPointController>().resetForNewSession());
    safely(() => context.read<CouponController>().resetForNewSession());
    safely(() => context.read<RefundController>().resetForNewSession());
    // SEC-9: the rest of the account's own data.
    safely(() => context.read<ChatController>().resetForNewSession());
    safely(() => context.read<ReviewController>().resetForNewSession());
    safely(() => context.read<SupportTicketController>().resetForNewSession());
    safely(() => context.read<ReOrderController>().resetForNewSession());
    safely(() => context.read<NotificationController>().resetForNewSession());
    // OI-034: the restock list and the comparison list are per account too.
    safely(() => context.read<RestockController>().resetForNewSession());
    safely(() => context.read<CompareController>().resetForNewSession());
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
