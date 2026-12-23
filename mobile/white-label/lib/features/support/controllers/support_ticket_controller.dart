import 'package:syriapharmacy/features/support/domain/models/support_reply_model.dart';
import 'package:syriapharmacy/features/support/domain/models/support_ticket_body.dart';
import 'package:syriapharmacy/features/support/domain/models/support_ticket_model.dart';
import 'package:syriapharmacy/features/support/domain/services/support_ticket_service_interface.dart';
import 'package:syriapharmacy/helper/api_checker.dart';
import 'package:flutter/material.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/helper/image_size_checker.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'dart:async';
import 'package:http/http.dart' as http;
import 'package:image_picker/image_picker.dart';

class SupportTicketController extends ChangeNotifier {
  final SupportTicketServiceInterface supportTicketServiceInterface;
  SupportTicketController({required this.supportTicketServiceInterface});

  List<SupportTicketModel>? _supportTicketList;
  List<SupportReplyModel>? _supportReplyList;
  bool _isLoading = false;

  List<SupportTicketModel>? get supportTicketList => _supportTicketList;
  List<SupportReplyModel>? get supportReplyList => _supportReplyList != null
      ? _supportReplyList!.reversed.toList()
      : _supportReplyList;
  bool get isLoading => _isLoading;

  /// Null when the ticket could not be sent at all (OI-043).
  Future<http.StreamedResponse?> createSupportTicket(
      SupportTicketBody supportTicketBody) async {
    _isLoading = true;
    notifyListeners();
    try {
      final http.StreamedResponse response = await supportTicketServiceInterface
          .createNewSupportTicket(supportTicketBody, pickedImageFileStored);
      if (response.statusCode == 200) {
        _snack('support_ticket_created_successfully', SnackBarType.success);
        _popScreen();
        getSupportTicketList();
      }
      return response;
    } catch (error) {
      debugPrint('support ticket upload failed (${error.runtimeType})');
      _snack('something_went_wrong', SnackBarType.error);
      return null;
    } finally {
      _pickedImageFiles = [];
      pickedImageFileStored = [];
      _isLoading = false;
      notifyListeners();
    }
  }

  /// These three resolve the context at the point of use. A `BuildContext`
  /// held in a local across an `await` is what
  /// `use_build_context_synchronously` warns about, and the warning is right:
  /// the tree may be gone by then.
  void _snack(String key, SnackBarType type) {
    final context = Get.context;
    if (context == null) return;
    showCustomSnackBarWidget(getTranslated(key, context), context,
        snackBarType: type);
  }

  void _popScreen() {
    final context = Get.context;
    if (context == null) return;
    Navigator.pop(context);
  }

  void _refreshReplies(int? ticketID) {
    final context = Get.context;
    if (context == null) return;
    getSupportTicketReplyList(context, ticketID);
  }

  Future<void> getSupportTicketList() async {
    ApiResponseModel apiResponse =
        await supportTicketServiceInterface.getList();
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      _supportTicketList = [];
      apiResponse.response!.data.forEach((supportTicket) =>
          _supportTicketList!.add(SupportTicketModel.fromJson(supportTicket)));
    } else {
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
  }

  Future<void> getSupportTicketReplyList(
      BuildContext context, int? ticketID) async {
    _supportReplyList = null;
    ApiResponseModel apiResponse = await supportTicketServiceInterface
        .getSupportReplyList(ticketID.toString());
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      _supportReplyList = [];
      apiResponse.response!.data.forEach((supportReply) =>
          _supportReplyList!.add(SupportReplyModel.fromJson(supportReply)));
    } else {
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
  }

  /// Null when the reply could not be sent at all (OI-043).
  Future<http.StreamedResponse?> sendReply(
      int? ticketID, String message) async {
    _isLoading = true;
    notifyListeners();
    try {
      final http.StreamedResponse response = await supportTicketServiceInterface
          .sendReply(ticketID.toString(), message, pickedImageFileStored);
      if (response.statusCode == 200) _refreshReplies(ticketID);
      return response;
    } catch (error) {
      debugPrint('support reply upload failed (${error.runtimeType})');
      _snack('something_went_wrong', SnackBarType.error);
      return null;
    } finally {
      _pickedImageFiles = [];
      pickedImageFileStored = [];
      _isLoading = false;
      notifyListeners();
    }
  }

  Future<void> closeSupportTicket(int? ticketID) async {
    ApiResponseModel apiResponse = await supportTicketServiceInterface
        .closeSupportTicket(ticketID.toString());
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      getSupportTicketList();
      showCustomSnackBarWidget(
          getTranslated('ticket_closed_successfully', Get.context!),
          Get.context!,
          snackBarType: SnackBarType.success);
    } else {
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
  }

  List<String> priority = ['urgent', 'high', 'medium', 'low'];
  int selectedPriorityIndex = -1;
  /// The placeholder of the priority picker. Empty until
  /// [setInitialSelectedPriority] fills it from the translations: reading a
  /// translation needs a context, and a field initialiser that reaches for
  /// `Get.context` makes this controller unusable outside a running app (and
  /// so untestable). `AddTicketScreen.initState` calls it before the first
  /// build, so the picker reads the same as before.
  String selectedPriority = '';
  String selectedPriorityEn = '';

  void setInitialSelectedPriority() {
    selectedPriority = getTranslated('select_priority', Get.context!) ?? '';
    selectedPriorityIndex = -1;
    selectedPriorityEn = '';
  }

  void setSelectedPriority(int index, {bool reload = true}) {
    selectedPriorityIndex = index;
    selectedPriority =
        getTranslated(priority[selectedPriorityIndex], Get.context!) ?? 'High';
    selectedPriorityEn = priority[selectedPriorityIndex];
    notifyListeners();
  }

  List<XFile> _pickedImageFiles = [];
  List<XFile>? get pickedImageFile => _pickedImageFiles;
  List<XFile> pickedImageFileStored = [];
  void pickMultipleImage(bool isRemove, {int? index}) async {
    if (isRemove) {
      if (index != null) {
        pickedImageFileStored.removeAt(index);
      }
    } else {
      _pickedImageFiles =
          await ImageValidationHelper.validateAndPickMultipleImages(
        context: Get.context!,
      );

      for (XFile image in _pickedImageFiles) {
        pickedImageFileStored.add(image);
      }
    }
    notifyListeners();
  }

  /// Drops this shopper's tickets, the replies in them and the attachments
  /// they had picked (SEC-9).
  void resetForNewSession() {
    _supportTicketList = null;
    _supportReplyList = null;
    _pickedImageFiles = [];
    pickedImageFileStored = [];
    selectedPriorityIndex = -1;
    selectedPriorityEn = '';
    _isLoading = false;
    notifyListeners();
  }

}
