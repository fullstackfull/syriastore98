import 'dart:io';

import 'package:dio/dio.dart';
import 'package:file_picker/file_picker.dart';
import 'package:image_picker/image_picker.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/chat/domain/models/message_body.dart';
import 'package:syriapharmacy/features/chat/domain/services/chat_service_interface.dart';
import 'package:syriapharmacy/features/compare/domain/services/compare_service_interface.dart';
import 'package:syriapharmacy/features/notification/domain/services/notification_service_interface.dart';
import 'package:syriapharmacy/features/reorder/domain/services/re_order_service_interface.dart';
import 'package:syriapharmacy/features/restock/domain/services/restock_service_interface.dart';
import 'package:syriapharmacy/features/review/domain/models/review_body.dart';
import 'package:syriapharmacy/features/review/domain/services/review_service_interface.dart';
import 'package:syriapharmacy/features/support/domain/models/support_ticket_body.dart';
import 'package:syriapharmacy/features/support/domain/services/support_ticket_service_interface.dart';

/// Services that answer from a literal payload, so a controller can be filled
/// with one account's data and then reset (SEC-9) without any network.
///
/// The payloads are the smallest shape each controller parses; the values are
/// fictional.
ApiResponseModel<Response> ok(Object? body) => ApiResponseModel<Response>(
      Response<Object?>(
        requestOptions: RequestOptions(path: '/fake'),
        statusCode: 200,
        data: body,
      ),
      null,
      true,
    );

class FakeChatService implements ChatServiceInterface {
  @override
  Future<dynamic> getChatList(String type, int offset) async => ok(const {
        'total_size': 1,
        'limit': '10',
        'offset': '1',
        'chat': [
          {
            'id': 1,
            'seller_id': 7,
            'last_message': 'is this in stock?',
            'unseen_message_count': 0,
          }
        ],
      });

  @override
  Future<dynamic> searchChat(String type, String search) async =>
      getChatList(type, 1);

  @override
  Future<dynamic> getMessageList(String type, int? id, int offset) async =>
      ok(const {'total_size': 0, 'limit': '10', 'offset': '1', 'message': []});

  @override
  Future<dynamic> seenMessage(int id, String type) async => ok(const {});

  @override
  Future<dynamic> sendMessage(MessageBody messageBody, String type,
          List<XFile?> file, List<PlatformFile>? platformFile) async =>
      ok(const {});
}

class FakeReviewService implements ReviewServiceInterface {
  @override
  Future<dynamic> get(String id, {int offset = 1, int limit = 10}) async =>
      ok(const {
        'total_size': 1,
        'average_rating': '4.5',
        'reviews': [
          {'comment': 'fast delivery', 'rating': 5}
        ],
      });

  @override
  Future<dynamic> submitReview(
          ReviewBody reviewBody, List<File> files, bool update) async =>
      ok(const {'message': 'saved'});

  @override
  Future<dynamic> getOrderWiseReview(String productID, String orderId) async =>
      ok(const {});

  @override
  Future<dynamic> deleteOrderWiseReviewImage(String id, String name) async =>
      ok(const {});

  @override
  Future<dynamic> getDeliveryManReview(String orderId) async =>
      ok(const {'comment': 'polite', 'rating': 4});

  @override
  Future<dynamic> submitDeliveryManReview(
          String orderId, String comment, String rating) async =>
      ok(const {'message': 'saved'});
}

class FakeSupportTicketService implements SupportTicketServiceInterface {
  @override
  Future<dynamic> getList({int? offset = 1}) async => ok(const [
        {
          'id': 3,
          'subject': 'where is my order',
          'status': 'open',
          'priority': 'high',
        }
      ]);

  /// The controller parses the reply list as a list, the ticket list too.

  @override
  Future<dynamic> getSupportReplyList(String ticketID) async => ok(const [
        {'id': 9, 'message': 'we are checking', 'admin_id': 1}
      ]);

  @override
  Future<dynamic> createNewSupportTicket(
          SupportTicketBody supportTicketModel, List<XFile?> file) async =>
      ok(const {'message': 'created'});

  @override
  Future<dynamic> sendReply(
          String ticketID, String message, List<XFile?> file) async =>
      ok(const {'message': 'sent'});

  @override
  Future<dynamic> closeSupportTicket(String ticketID) async =>
      ok(const {'message': 'closed'});
}

class FakeReOrderService implements ReOrderServiceInterface {
  @override
  Future<dynamic> reorder(String orderId) async => ok(const {'message': 'ok'});
}

class FakeNotificationService implements NotificationServiceInterface {
  @override
  Future<dynamic> getList({int? offset = 1}) async => ok(const {
        'total_size': 1,
        'limit': 10,
        'offset': 1,
        'notification': [
          {
            'id': 5,
            'title': 'your order shipped',
            'description': 'on its way',
            'notification_count': 1,
          }
        ],
      });

  @override
  Future<dynamic> seenNotification(int id) async => ok(const {});
}

/// The signed-in person's restock list: the products they asked to be told
/// about. One row is enough to prove it is dropped.
class FakeRestockService implements RestockServiceInterface {
  FakeRestockService({this.productName = 'A-only product'});
  final String productName;

  @override
  Future<dynamic> getRestockProductList(String offset, bool getAll) async =>
      ok(<String, dynamic>{
        'total_size': 1,
        'limit': '10',
        'offset': '1',
        'data': <dynamic>[
          <String, dynamic>{
            'id': 11,
            'product_id': 501,
            'fcm_topic': 'restock-501',
            'product': <String, dynamic>{'id': 501, 'name': productName},
          },
        ],
      });

  @override
  Future<dynamic> reorder(String orderId) async => ok(<String, dynamic>{});

  @override
  Future<dynamic> deleteRestockProduct(String? type, String? id) async =>
      ok(<String, dynamic>{});
}

/// The signed-in person's comparison list.
class FakeCompareService implements CompareServiceInterface {
  FakeCompareService({this.productId = 707});
  final int productId;

  @override
  Future<dynamic> getList() async => ok(<String, dynamic>{
        'compare_lists': <dynamic>[
          <String, dynamic>{
            'id': 3,
            'product_id': productId,
            'product': <String, dynamic>{'id': productId, 'name': 'A-only'},
          },
        ],
      });

  @override
  Future<dynamic> addCompareProductList(int id) async =>
      ok(<String, dynamic>{'message': 'added'});

  @override
  Future<dynamic> removeAllCompareProductList() async =>
      ok(<String, dynamic>{'message': 'removed'});

  @override
  Future<dynamic> replaceCompareProductList(
          int compareId, int productId) async =>
      ok(<String, dynamic>{'message': 'replaced'});

  @override
  Future<dynamic> getAttributeList() async => ok(<dynamic>[]);
}
