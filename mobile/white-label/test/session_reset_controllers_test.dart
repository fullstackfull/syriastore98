import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/features/chat/controllers/chat_controller.dart';
import 'package:syriapharmacy/features/compare/controllers/compare_controller.dart';
import 'package:syriapharmacy/features/notification/controllers/notification_controller.dart';
import 'package:syriapharmacy/features/reorder/controllers/re_order_controller.dart';
import 'package:syriapharmacy/features/restock/controllers/restock_controller.dart';
import 'package:syriapharmacy/features/review/controllers/review_controller.dart';
import 'package:syriapharmacy/features/support/controllers/support_ticket_controller.dart';

import 'helpers/session_reset_fakes.dart';

/// SEC-9: the controllers that hold one account's own data must drop it when
/// the session ends, or the next person to use the device sees the previous
/// shopper's conversations, reviews, tickets, re-orders and notifications.
///
/// Each controller is driven with a fake service, so nothing talks to a
/// backend; the assertion is that the account-specific state is gone and that
/// the listeners were told.
void main() {
  test('the chat controller drops the conversations and the drafts', () async {
    final controller = ChatController(chatServiceInterface: FakeChatService());
    await controller.getChatList(1, userType: 1);
    expect(controller.chatModel, isNotNull);

    var notified = 0;
    controller.addListener(() => notified++);
    controller.resetForNewSession();

    expect(controller.chatModel, isNull);
    expect(controller.deliverymanChatModel, isNull);
    expect(controller.searchChatModel, isNull);
    expect(controller.searchDeliverymanChatModel, isNull);
    expect(controller.imageFile, isNull);
    expect(controller.isLoading, isFalse);
    expect(controller.userTypeIndex, 0);
    expect(notified, 1);
  });

  test('the review controller drops the reviews and the draft rating',
      () async {
    final controller =
        ReviewController(reviewServiceInterface: FakeReviewService());
    await controller.getReviewList(1, productSlug: 'vitamin-c');
    controller.setRating(4);
    expect(controller.reviewList, isNotNull);
    expect(controller.rating, 4);

    var notified = 0;
    controller.addListener(() => notified++);
    controller.resetForNewSession();

    expect(controller.reviewList, isNull);
    expect(controller.rating, 0);
    expect(controller.deliveryManReview, isNull);
    expect(controller.errorText, isNull);
    expect(controller.isLoading, isFalse);
    expect(notified, 1);
  });

  test('the support controller drops the tickets, replies and attachments',
      () async {
    final controller = SupportTicketController(
        supportTicketServiceInterface: FakeSupportTicketService());
    await controller.getSupportTicketList();
    expect(controller.supportTicketList, isNotNull);

    var notified = 0;
    controller.addListener(() => notified++);
    controller.resetForNewSession();

    expect(controller.supportTicketList, isNull);
    expect(controller.supportReplyList, isNull);
    expect(controller.pickedImageFile, isEmpty);
    expect(controller.pickedImageFileStored, isEmpty);
    expect(controller.selectedPriorityIndex, -1);
    expect(controller.isLoading, isFalse);
    expect(notified, 1);
  });

  test('the re-order controller drops the loading flag', () {
    final controller =
        ReOrderController(reOrderServiceInterface: FakeReOrderService());
    var notified = 0;
    controller.addListener(() => notified++);
    controller.resetForNewSession();
    expect(controller.isLoading, isFalse);
    expect(notified, 1);
  });

  test('the notification controller drops the notification list', () async {
    final controller = NotificationController(
        notificationServiceInterface: FakeNotificationService());
    await controller.getNotificationList(1);
    expect(controller.notificationModel, isNotNull);

    var notified = 0;
    controller.addListener(() => notified++);
    controller.resetForNewSession();

    expect(controller.notificationModel, isNull);
    expect(notified, 1);
  });

  /// OI-034, the half Session 12 left open. The restock list is the products
  /// one account asked to be told about, and the comparison list is what that
  /// account is comparing — both come from the backend per user, and both sat
  /// in memory with nothing dropping them when the session ended. On a shared
  /// device the next person saw them until a refresh happened to overwrite
  /// them, which is not a guarantee.
  test('the restock controller drops the account\'s restock list', () async {
    final controller =
        RestockController(restockServiceInterface: FakeRestockService());
    await controller.getRestockProductList(1);
    expect(controller.restockProductModel?.data, isNotEmpty,
        reason: 'the fixture must actually load, or this measures nothing');

    var notified = 0;
    controller.addListener(() => notified++);
    controller.resetForNewSession();

    expect(controller.restockProductModel, isNull);
    expect(controller.isLoading, isFalse);
    expect(notified, greaterThan(0));
  });

  test('the compare controller drops the account\'s comparison list', () async {
    final controller =
        CompareController(compareServiceInterface: FakeCompareService());
    controller.getCompareList();
    await Future<void>.delayed(Duration.zero);
    expect(controller.compIds, isNotEmpty,
        reason: 'the fixture must actually load, or this measures nothing');
    expect(controller.compareModel, isNotNull);

    var notified = 0;
    controller.addListener(() => notified++);
    controller.resetForNewSession();

    expect(controller.compIds, isEmpty);
    expect(controller.compareModel, isNull);
    expect(notified, greaterThan(0));
  });

  /// The point of the two above, stated as the thing that must not happen.
  test('user B does not inherit user A\'s restock or comparison state',
      () async {
    final restock =
        RestockController(restockServiceInterface: FakeRestockService());
    final compare =
        CompareController(compareServiceInterface: FakeCompareService());

    // A signs in and both lists load.
    await restock.getRestockProductList(1);
    compare.getCompareList();
    await Future<void>.delayed(Duration.zero);
    final aProduct = restock.restockProductModel!.data!.first.productId;
    final aCompared = List<int>.of(compare.compIds);
    expect(aProduct, isNotNull);
    expect(aCompared, isNotEmpty);

    // The session ends.
    restock.resetForNewSession();
    compare.resetForNewSession();

    // B arrives before any refresh completes.
    expect(restock.restockProductModel, isNull,
        reason: "B must not see A's restock list, not even briefly");
    expect(compare.compIds, isNot(contains(aCompared.first)));
    expect(compare.compareModel, isNull);
  });
}
