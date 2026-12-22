import 'dart:convert';

import 'package:drift/drift.dart';
import 'package:syriapharmacy/data/local/cache_response.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/order/domain/models/order_model.dart';
import 'package:syriapharmacy/features/order/domain/services/order_service_interface.dart';
import 'package:syriapharmacy/helper/api_checker.dart';
import 'dart:async';
import 'package:flutter/material.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

class OrderController with ChangeNotifier {
  final OrderServiceInterface orderServiceInterface;
  OrderController({required this.orderServiceInterface});

  bool _isLoading = false;
  bool get isLoading => _isLoading;

  OrderModel? orderModel;
  OrderModel? deliveredOrderModel;
  Future<void> getOrderList(int offset, String status,
      {String? type, bool refresh = false}) async {
    var localData = await database.getCacheResponseById(AppConstants.orderUri);

    if (type == 'reorder') {
      if (localData != null) {
        deliveredOrderModel =
            OrderModel.fromJson(jsonDecode(localData.response));
        notifyListeners();
      }
    }

    if (offset == 1) {
      orderModel = null;
      if (refresh) {
        notifyListeners();
      }
    }

    ApiResponseModel apiResponse =
        await orderServiceInterface.getOrderList(offset, status, type: type);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      if (offset == 1) {
        orderModel = OrderModel.fromJson(apiResponse.response?.data);
        if (type == 'reorder') {
          deliveredOrderModel = OrderModel.fromJson(apiResponse.response?.data);

          if (localData != null) {
            await database.updateCacheResponse(
                AppConstants.orderUri,
                CacheResponseCompanion(
                  endPoint: const Value(AppConstants.orderUri),
                  header: Value(jsonEncode(apiResponse.response!.headers.map)),
                  response: Value(jsonEncode(apiResponse.response!.data)),
                ));
          } else {
            await database.insertCacheResponse(
              CacheResponseCompanion(
                endPoint: const Value(AppConstants.orderUri),
                header: Value(jsonEncode(apiResponse.response!.headers.map)),
                response: Value(jsonEncode(apiResponse.response!.data)),
              ),
            );
          }
        }
      } else {
        orderModel!.orders!
            .addAll(OrderModel.fromJson(apiResponse.response?.data).orders!);
        orderModel!.offset =
            OrderModel.fromJson(apiResponse.response?.data).offset;
        orderModel!.totalSize =
            OrderModel.fromJson(apiResponse.response?.data).totalSize;
      }
    } else {
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
  }

  int _orderTypeIndex = 0;
  int get orderTypeIndex => _orderTypeIndex;

  String selectedType = 'ongoing';
  void setIndex(int index, {bool notify = true}) {
    _orderTypeIndex = index;
    if (notify) {
      notifyListeners();
    }
    if (_orderTypeIndex == 0) {
      selectedType = 'ongoing';
      getOrderList(1, 'ongoing');
    } else if (_orderTypeIndex == 1) {
      selectedType = 'delivered';
      getOrderList(1, 'delivered');
    } else if (_orderTypeIndex == 2) {
      selectedType = 'canceled';
      getOrderList(1, 'canceled');
    }
    if (notify) {
      notifyListeners();
    }
  }

  Orders? trackingModel;
  Future<void> initTrackingInfo(String orderID) async {
    ApiResponseModel apiResponse =
        await orderServiceInterface.getTrackingInfo(orderID);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      trackingModel = Orders.fromJson(apiResponse.response!.data);
    }
    notifyListeners();
  }

  Future<ApiResponseModel> cancelOrder(
      BuildContext context, int? orderId) async {
    _isLoading = true;
    ApiResponseModel apiResponse =
        await orderServiceInterface.cancelOrder(orderId);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      _isLoading = false;
    } else {
      _isLoading = false;
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  void resetOrderList({bool isUpdate = true}) {
    orderModel = null;
    deliveredOrderModel = null;

    if (isUpdate) {
      notifyListeners();
    }
  }
}
