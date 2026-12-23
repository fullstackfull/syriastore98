import 'package:syriapharmacy/core/firebase/push_gateway.dart';
import 'package:syriapharmacy/core/firebase/session_topics.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/restock/domain/services/restock_service_interface.dart';
import 'package:syriapharmacy/helper/route_healper.dart';
import 'package:syriapharmacy/main.dart';
import 'dart:async';
import 'package:flutter/material.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import '../domain/models/restock_product_model.dart';

class RestockController with ChangeNotifier {
  final RestockServiceInterface restockServiceInterface;
  RestockController({required this.restockServiceInterface});

  bool _isLoading = false;
  bool get isLoading => _isLoading;

  bool _isBottomSheetOpen = false;
  bool get isBottomSheetOpen => _isBottomSheetOpen;

  final bool _isDeleteLoading = false;
  bool get isDeleteLoading => _isDeleteLoading;

  RestockProductModel? restockProductModel;

  /// Drops this account's restock list when the session ends (OI-034).
  ///
  /// The list is the products *one person* asked to be told about, fetched
  /// per user from the backend. Nothing used to clear it, so on a shared
  /// device the next person saw it until some later refresh happened to
  /// overwrite it — which is not a guarantee. The push subscriptions behind
  /// it are released separately, by the session teardown.
  void resetForNewSession() {
    restockProductModel = null;
    _isLoading = false;
    _isBottomSheetOpen = false;
    notifyListeners();
  }

  Future<ApiResponseModel> reorder({String? orderId}) async {
    _isLoading = true;
    ApiResponseModel apiResponse =
        await restockServiceInterface.reorder(orderId!);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      showCustomSnackBarWidget(
          apiResponse.response?.data['message'], Get.context!,
          snackBarType: SnackBarType.success);
      RouterHelper.getCartScreenRoute(action: RouteAction.push);
    }
    notifyListeners();
    return apiResponse;
  }

  Future<void> getRestockProductList(int offset, {bool getAll = false}) async {
    _isLoading = true;
    ApiResponseModel apiResponse = await restockServiceInterface
        .getRestockProductList(offset.toString(), getAll);

    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      _isLoading = false;
      if (offset == 1) {
        restockProductModel =
            RestockProductModel.fromJson(apiResponse.response?.data);
        if (getAll && restockProductModel!.data!.isNotEmpty) {
          subscribeTopic(restockProductModel?.data ?? []);
        }
      } else {
        restockProductModel!.data!.addAll(
            RestockProductModel.fromJson(apiResponse.response?.data).data!);
        restockProductModel!.offset =
            RestockProductModel.fromJson(apiResponse.response?.data).offset;
        restockProductModel!.totalSize =
            RestockProductModel.fromJson(apiResponse.response?.data).totalSize;
      }
      _isLoading = false;
      notifyListeners();
    }
  }

  void subscribeTopic(List<Data> data) async {
    final topics = data.map((item) => item.fcmTopic);
    // These belong to the signed-in person, not to the install: recorded so
    // the session ending unsubscribes them (OI-034). Through the gateway
    // either way: no throw without Firebase, none for a missing topic.
    final session = SessionTopics.current;
    if (session != null) {
      await session.subscribe(topics);
      return;
    }
    await PushGateways.current.subscribeToTopics(topics);
  }

  Future<void> deleteRestockProduct(
      String? id, String? type, int? index) async {
    _isLoading = true;
    ApiResponseModel apiResponse =
        await restockServiceInterface.deleteRestockProduct(type, id);

    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      if (index != null) {
        restockProductModel!.data!.removeAt(index);
        restockProductModel!.totalSize = (restockProductModel!.totalSize! - 1);
      } else if (type == 'all') {
        restockProductModel!.data = [];
        restockProductModel!.totalSize = 0;
      }
      _isLoading = false;
      notifyListeners();
    }
  }

  void emptyReStockData() {
    restockProductModel = null;
    notifyListeners();
  }

  void setBottomSheetOpen(bool value) {
    _isBottomSheetOpen = value;
    notifyListeners();
  }
}
