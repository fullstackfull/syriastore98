import 'dart:io';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/order_details/controllers/order_details_controller.dart';
import 'package:syriapharmacy/features/refund/domain/models/refund_info_model.dart';
import 'package:syriapharmacy/features/refund/domain/models/refund_result_model.dart';
import 'package:syriapharmacy/features/refund/domain/services/refund_service_interface.dart';
import 'package:syriapharmacy/helper/image_size_checker.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/main.dart';
import 'dart:async';
import 'package:flutter/material.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'package:image_picker/image_picker.dart';
import 'package:http/http.dart' as http;
import 'package:provider/provider.dart';

class RefundController with ChangeNotifier {
  final RefundServiceInterface refundServiceInterface;
  RefundController({required this.refundServiceInterface});

  bool _isLoading = false;
  bool _isRefund = false;
  bool get isRefund => _isRefund;
  bool get isLoading => _isLoading;
  XFile? _imageFile;
  XFile? get imageFile => _imageFile;
  List<XFile?> refundImage = [];
  RefundInfoModel? _refundInfoModel;
  RefundInfoModel? get refundInfoModel => _refundInfoModel;
  RefundResultModel? _refundResultModel;
  RefundResultModel? get refundResultModel => _refundResultModel;

  int? _selectedOrderDetailsId;
  int? get getSelectedOrderDetailsId => _selectedOrderDetailsId;

  bool isRefundRequestedFor(int orderDetailsId) {
    if (_refundInfoModel == null) return false;
    if (_selectedOrderDetailsId == orderDetailsId) {
      return _refundInfoModel?.alreadyRequested ?? false;
    }
    return false;
  }

  void pickRefundImage(bool isRemove) async {
    if (isRemove) {
      _imageFile = null;
      refundImage = [];
    } else {
      final imageFile = await ImageValidationHelper.validateAndPickImage(
        source: ImageSource.gallery,
        context: Get.context!,
      );

      if (imageFile != null && File(imageFile.path).existsSync()) {
        refundImage.add(imageFile);
      }
    }
    notifyListeners();
  }

  void removeRefundImage(int index) {
    if (index >= 0 && index < refundImage.length) {
      refundImage.removeAt(index);
    }
    notifyListeners();
  }

  /// Null when the request could not be sent at all (OI-043).
  ///
  /// The only call site ignores the answer, so nothing had to change there;
  /// what mattered was that an exception used to escape before
  /// `_isLoading = false`, leaving the sheet's spinner turning for good.
  Future<http.StreamedResponse?> refundRequest(String orderId,
      int orderDetailsId, double? amount, String refundReason) async {
    setSelectedOrderDetailsId(orderDetailsId);
    _isLoading = true;
    notifyListeners();
    try {
      final http.StreamedResponse response =
          await refundServiceInterface.refundRequest(
              orderDetailsId, amount, refundReason, refundImage);
      if (response.statusCode == 200) {
        _onRequested(orderId);
        getRefundReqInfo(orderDetailsId);
      }
      return response;
    } catch (error) {
      debugPrint('refund request failed (${error.runtimeType})');
      _snack('something_went_wrong', SnackBarType.error);
      return null;
    } finally {
      _imageFile = null;
      refundImage = [];
      _isLoading = false;
      notifyListeners();
    }
  }

  /// Closes the sheet, says it worked and refreshes the order — resolving the
  /// context at the point of use.
  ///
  /// Deliberately a separate synchronous method: a `BuildContext` held in a
  /// local across an `await` is what `use_build_context_synchronously` warns
  /// about, and the warning is right — the tree may be gone by then.
  void _onRequested(String orderId) {
    final context = Get.context;
    if (context == null) return;
    Navigator.pop(context);
    showCustomSnackBarWidget(
        getTranslated('successfully_requested_for_refund', context), context,
        snackBarType: SnackBarType.success);
    Provider.of<OrderDetailsController>(context, listen: false)
        .getOrderDetails(orderId);
  }

  void _snack(String key, SnackBarType type) {
    final context = Get.context;
    if (context == null) return;
    showCustomSnackBarWidget(getTranslated(key, context), context,
        snackBarType: type);
  }

  Future<ApiResponseModel> getRefundReqInfo(int? orderDetailId) async {
    setSelectedOrderDetailsId(orderDetailId);
    _isRefund = true;
    notifyListeners();

    ApiResponseModel apiResponse =
        await refundServiceInterface.getRefundInfo(orderDetailId);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      _refundInfoModel = RefundInfoModel.fromJson(apiResponse.response!.data);
      _isRefund = false;
    } else if (apiResponse.response?.statusCode == 202) {
      _isRefund = false;
      showCustomSnackBarWidget(
          apiResponse.response!.data['message'], Get.context!,
          snackBarType: SnackBarType.warning);
    }
    notifyListeners();
    return apiResponse;
  }

  Future<ApiResponseModel> getRefundResult(
      BuildContext context, int? orderDetailId) async {
    _isLoading = true;
    ApiResponseModel apiResponse =
        await refundServiceInterface.getRefundResult(orderDetailId);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      _isLoading = false;
      _refundResultModel =
          RefundResultModel.fromJson(apiResponse.response!.data);
    }
    notifyListeners();
    return apiResponse;
  }

  void setSelectedOrderDetailsId(int? orderDetailsId) {
    _selectedOrderDetailsId = orderDetailsId;
  }

  void removeRefundDetails() {
    _refundResultModel = null;
    notifyListeners();
  }

  /// Forgets the previous user's refund draft and answers when a session ends.
  void resetForNewSession() {
    _isLoading = false;
    _isRefund = false;
    _imageFile = null;
    refundImage = [];
    _refundInfoModel = null;
    _refundResultModel = null;
    _selectedOrderDetailsId = null;
    notifyListeners();
  }
}
