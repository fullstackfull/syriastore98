import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/features/chat/controllers/chat_controller.dart';
import 'package:syriapharmacy/features/chat/domain/models/message_body.dart';
import 'package:syriapharmacy/features/chat/domain/services/chat_service_interface.dart';
import 'package:syriapharmacy/features/profile/domain/models/profile_model.dart';
import 'package:syriapharmacy/features/profile/controllers/profile_contrroller.dart';
import 'package:syriapharmacy/features/profile/domain/services/profile_service_interface.dart';
import 'package:syriapharmacy/features/refund/controllers/refund_controller.dart';
import 'package:syriapharmacy/features/refund/domain/services/refund_service_interface.dart';
import 'package:syriapharmacy/features/review/controllers/review_controller.dart';
import 'package:image_picker/image_picker.dart';
import 'package:file_picker/file_picker.dart';
import 'package:syriapharmacy/features/review/domain/models/review_body.dart';
import 'package:syriapharmacy/features/review/domain/services/review_service_interface.dart';
import 'package:syriapharmacy/features/support/controllers/support_ticket_controller.dart';
import 'package:syriapharmacy/features/support/domain/models/support_ticket_body.dart';
import 'package:syriapharmacy/features/support/domain/services/support_ticket_service_interface.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// OI-043. Five flows upload a multipart form: the profile photo, a product
/// review, a refund request, a chat attachment and a support ticket. Each one
/// did this:
///
/// ```dart
/// _isLoading = true; notifyListeners();
/// final response = await service.upload(...);   // unguarded
/// ... _isLoading = false; notifyListeners();
/// ```
///
/// Nothing caught the await. A dropped connection, a 60-second timeout (the
/// one API-2 introduced), a certificate the device will not accept, or a
/// decode of a non-JSON error page all throw straight past the reset — so
/// `_isLoading` stays true, `notifyListeners` never runs, and the user is
/// left with a spinner that never stops and no reason given. The controllers
/// live as long as the app, so the next attempt finds the flag still set.
///
/// These tests are the failure path only: every fake throws.
class _Throws implements Exception {
  const _Throws();
  @override
  String toString() => 'the connection went away';
}

class _Profile implements ProfileServiceInterface {
  @override
  Future<dynamic> updateProfile(ProfileModel userInfoModel, String pass,
          File? file, String token) async =>
      throw const _Throws();

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnsupportedError('${invocation.memberName}');
}

class _Review implements ReviewServiceInterface {
  @override
  Future<dynamic> submitReview(
          ReviewBody reviewBody, List<File> files, bool update) async =>
      throw const _Throws();

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnsupportedError('${invocation.memberName}');
}

class _Refund implements RefundServiceInterface {
  @override
  Future<dynamic> refundRequest(int? orderDetailsId, double? amount,
          String refundReason, List<XFile?> file) async =>
      throw const _Throws();

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnsupportedError('${invocation.memberName}');
}

class _Chat implements ChatServiceInterface {
  @override
  Future<dynamic> sendMessage(MessageBody messageBody, String type,
          List<XFile?> file, List<PlatformFile>? platformFile) async =>
      throw const _Throws();

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnsupportedError('${invocation.memberName}');
}

class _Support implements SupportTicketServiceInterface {
  @override
  Future<dynamic> createNewSupportTicket(
          SupportTicketBody supportTicketModel, List<XFile?> file) async =>
      throw const _Throws();

  @override
  Future<dynamic> sendReply(
          String ticketID, String message, List<XFile?> file) async =>
      throw const _Throws();

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnsupportedError('${invocation.memberName}');
}

void main() {
  // The controllers reach for a context to show their snackbars; there is
  // none here, and that must not be what decides whether the flag is cleared.
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() => SharedPreferences.setMockInitialValues(<String, Object>{}));

  test('the profile upload stops its spinner and says what happened', () async {
    final prefs = await SharedPreferences.getInstance();
    final c = ProfileController(
        profileServiceInterface: _Profile(), sharedPreferences: prefs);
    final answer = await c.updateUserInfo(
        ProfileModel(id: 7, fName: 'A'), '', null, 'tok');
    expect(c.isLoading, isFalse);
    expect(answer.isSuccess, isFalse);
    expect(answer.message, isNotNull);
  });

  test('the review upload stops its spinner', () async {
    final c = ReviewController(reviewServiceInterface: _Review());
    final answer = await c.submitReview(
        ReviewBody(productId: '1', orderId: '2', comment: 'x', rating: '5'),
        <File>[],
        false);
    expect(c.isLoading, isFalse);
    expect(answer.isSuccess, isFalse);
  });

  test('the refund request stops its spinner', () async {
    final c = RefundController(refundServiceInterface: _Refund());
    final answer = await c.refundRequest('1', 2, 10.0, 'damaged');
    expect(c.isLoading, isFalse);
    expect(answer, isNull, reason: 'there is no response to hand back');
  });

  test('the chat upload stops its spinner', () async {
    final c = ChatController(chatServiceInterface: _Chat());
    final answer =
        await c.sendMessage(MessageBody(id: 1, message: 'hello'), userType: 1);
    expect(c.isSending, isFalse);
    expect(answer, isNull);
  });

  test('a support ticket stops its spinner', () async {
    final c =
        SupportTicketController(supportTicketServiceInterface: _Support());
    final answer =
        await c.createSupportTicket(SupportTicketBody('t', 's', 'd', 'low'));
    expect(c.isLoading, isFalse);
    expect(answer, isNull);
  });

  test('a support reply stops its spinner', () async {
    final c =
        SupportTicketController(supportTicketServiceInterface: _Support());
    final answer = await c.sendReply(4, 'a reply');
    expect(c.isLoading, isFalse);
    expect(answer, isNull);
  });
}
