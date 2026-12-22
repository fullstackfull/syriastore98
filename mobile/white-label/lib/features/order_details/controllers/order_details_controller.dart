import 'dart:io';
import 'package:flutter_downloader/flutter_downloader.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/checkout/controllers/checkout_controller.dart';
import 'package:syriapharmacy/features/offline_payment/domain/models/offline_payment_model.dart';
import 'package:syriapharmacy/features/order/domain/models/order_model.dart';
import 'package:syriapharmacy/features/order_details/domain/models/order_details_model.dart';
import 'package:syriapharmacy/features/order_details/domain/models/track_order_details_model.dart';
import 'package:syriapharmacy/features/order_details/domain/services/order_details_service_interface.dart';
import 'package:syriapharmacy/features/review/controllers/review_controller.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/helper/api_checker.dart';
import 'package:syriapharmacy/helper/route_healper.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/main.dart';
import 'dart:async';
import 'package:flutter/material.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/utill/app_constants.dart';
import 'package:image_picker/image_picker.dart';
import 'package:open_file/open_file.dart';
import 'package:open_file_manager/open_file_manager.dart';
import 'package:permission_handler/permission_handler.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';
import 'package:path_provider/path_provider.dart';
import 'package:path/path.dart' as path;

class OrderDetailsController with ChangeNotifier {
  final OrderDetailsServiceInterface orderDetailsServiceInterface;
  OrderDetailsController({required this.orderDetailsServiceInterface});

  bool _isLoading = false;
  bool get isLoading => _isLoading;
  bool _isDownloaodLoading = false;
  bool get isDownloaodLoading => _isDownloaodLoading;
  int _downloaodIndex = -1;
  int get downloaodIndex => _downloaodIndex;

  XFile? _imageFile;
  XFile? get imageFile => _imageFile;
  List<XFile?> _refundImage = [];
  List<XFile?> get refundImage => _refundImage;
  List<File> reviewImages = [];
  bool _isInvoiceLoading = false;
  bool get isInvoiceLoading => _isInvoiceLoading;

  bool _onlyDigital = true;
  bool get onlyDigital => _onlyDigital;

  void digitalOnly(bool value, {bool isUpdate = false}) {
    _onlyDigital = value;
    if (isUpdate) {
      notifyListeners();
    }
  }

  List<OrderDetailsModel>? _orderDetails;
  List<OrderDetailsModel>? get orderDetails => _orderDetails;

  TrackOrderDetailsModel? _trackOrderDetailsModel;
  TrackOrderDetailsModel? get trackOrderDetailsModel => _trackOrderDetailsModel;

  // bool isRefundRequestedForOrder(int orderId) {
  //   if (_orderDetails == null || _orderDetails!.isEmpty) return false;
  //
  //   return _orderDetails!.any((orderDetail) => orderDetail.orderId == orderId && orderDetail.refundReq != null && orderDetail.refundReq != 0);
  // }

  Future<ApiResponseModel> getOrderDetails(String orderID) async {
    _orderDetails = null;
    ApiResponseModel apiResponse =
        await orderDetailsServiceInterface.getOrderDetails(orderID);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      _orderDetails = null;
      _orderDetails = [];
      apiResponse.response!.data.forEach((order) {
        OrderDetailsModel orderDetailsModel = OrderDetailsModel.fromJson(order);
        _orderDetails!.add(orderDetailsModel);
      });
    } else {
      ApiChecker.checkApi(apiResponse);
    }
    // A loop that existed only to print every order id and price of the
    // signed-in customer, in every build, into logcat (D-013).
    notifyListeners();
    return apiResponse;
  }

  void emptyOrderDetails() {
    _orderDetails = null;
    orders = null;
    notifyListeners();
  }

  /// The invoice bytes, or null when the body is not bytes.
  ///
  /// This used to be `List<int>.from(response.data)`, which throws a TypeError
  /// whenever dio hands back a String — it does for any body whose content
  /// type is not JSON, so an HTML error page or a plain-text 500 took the
  /// whole method down.
  static List<int>? invoiceBytes(dynamic data) {
    if (data is List<int>) return data;
    if (data is List) {
      final out = <int>[];
      for (final element in data) {
        if (element is! int) return null;
        out.add(element);
      }
      return out;
    }
    return null;
  }

  /// Where an invoice is written.
  ///
  /// Not `/storage/emulated/0/Download`: that path is unwritable by an app
  /// targeting API 30 or later (`targetSdk = 36`, and
  /// `requestLegacyExternalStorage` is a no-op there), so the write raised a
  /// FileSystemException on every modern Android device, and on iOS the path
  /// does not exist at all. The app's own external directory is visible to a
  /// file manager and needs no permission; the documents directory is the
  /// fallback and the iOS answer.
  Future<Directory> invoiceDirectory() async {
    if (Platform.isAndroid) {
      final external = await getExternalStorageDirectory();
      if (external != null) return external;
    }
    return getApplicationDocumentsDirectory();
  }

  /// A snackbar that does not depend on a context being there.
  ///
  /// The context is read at the moment of use rather than carried across the
  /// awaits of a download: the caller's context may be gone by then, and the
  /// old code translated with the caller's context but displayed with
  /// `Get.context!`, so a null navigator context threw — from inside the
  /// region that was supposed to clear the loading flag.
  void _invoiceSnack(String key, SnackBarType type) {
    final ctx = Get.context;
    if (ctx == null) return;
    showCustomSnackBarWidget(getTranslated(key, ctx), ctx, snackBarType: type);
  }

  Future<ApiResponseModel> getOrderInvoice(String orderID) async {
    _isInvoiceLoading = true;
    notifyListeners();
    try {
      final ApiResponseModel apiResponse =
          await orderDetailsServiceInterface.getOrderInvoice(orderID);
      if (apiResponse.response?.statusCode != 200) {
        _invoiceSnack('invoice_download_failed', SnackBarType.error);
        return apiResponse;
      }
      final bytes = invoiceBytes(apiResponse.response!.data);
      if (bytes == null) {
        _invoiceSnack('invoice_download_failed', SnackBarType.error);
        return apiResponse;
      }
      await requestPermissions();
      final directory = await invoiceDirectory();
      var filePath = path.join(directory.path, '$orderID.pdf');
      var fileCounter = 1;
      while (await File(filePath).exists()) {
        filePath = path.join(directory.path, '$orderID($fileCounter).pdf');
        fileCounter++;
      }
      await File(filePath).writeAsBytes(bytes);
      await OpenFile.open(filePath);
      _invoiceSnack('invoice_downloaded_successfully', SnackBarType.success);
      return apiResponse;
    } catch (_) {
      // Whatever failed — the directory, the write, the viewer — the user is
      // told and the spinner stops. This controller lives for the whole app
      // session, so a flag left true here never recovers. The reason is not
      // logged: a path can carry the device owner's name.
      _invoiceSnack('invoice_download_failed', SnackBarType.error);
      return ApiResponseModel.withError('invoice download failed');
    } finally {
      _isInvoiceLoading = false;
      notifyListeners();
    }
  }

  Orders? orders;
  Future<void> getOrderFromOrderId(String orderID) async {
    ApiResponseModel apiResponse =
        await orderDetailsServiceInterface.getOrderFromOrderId(orderID);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      orders = Orders.fromJson(apiResponse.response!.data);
    }
    notifyListeners();
  }

  void pickImage(bool isRemove, {bool fromReview = false}) async {
    if (isRemove) {
      _imageFile = null;
      _refundImage = [];
      reviewImages = [];
    } else {
      _imageFile = await ImagePicker().pickImage(
          source: ImageSource.gallery, imageQuality: AppConstants.imageQuality);
      if (_imageFile != null) {
        if (fromReview) {
          reviewImages.add(File(_imageFile!.path));
        } else {
          _refundImage.add(_imageFile);
        }
      }
    }
    notifyListeners();
  }

  void removeImage(int index, {bool fromReview = false}) {
    if (fromReview) {
      reviewImages.removeAt(index);
    } else {
      _refundImage.removeAt(index);
    }

    notifyListeners();
  }

  void downloadFile(String url, String dir) async {
    await FlutterDownloader.enqueue(
      url: url,
      savedDir: dir,
      showNotification: true,
      saveInPublicStorage: true,
      openFileFromNotification: true,
    );
  }

  bool searching = false;
  Future<ApiResponseModel> trackOrder(
      {String? orderId, String? phoneNumber, bool isUpdate = true}) async {
    searching = true;
    if (isUpdate) {
      notifyListeners();
    }

    ApiResponseModel apiResponse =
        await orderDetailsServiceInterface.trackOrder(orderId!, phoneNumber!);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      searching = false;
      _orderDetails = [];
      apiResponse.response!.data.forEach(
          (order) => _orderDetails!.add(OrderDetailsModel.fromJson(order)));
    } else {
      searching = false;
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  Future<ApiResponseModel> getTrackOrderDetailsId(
      {String? orderId, bool isUpdate = true}) async {
    searching = true;
    if (isUpdate) {
      notifyListeners();
    }

    ApiResponseModel apiResponse =
        await orderDetailsServiceInterface.getTrackOrderDetailsId(orderId!);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      searching = false;
      _trackOrderDetailsModel = null;
      _trackOrderDetailsModel =
          TrackOrderDetailsModel.fromJson(apiResponse.response?.data);
    } else {
      searching = false;
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  Future<ApiResponseModel> downloadDigitalProduct({int? orderDetailsId}) async {
    ApiResponseModel apiResponse = await orderDetailsServiceInterface
        .downloadDigitalProduct(orderDetailsId!);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      Provider.of<AuthController>(Get.context!, listen: false).resendTime =
          (apiResponse.response!.data["time_count_in_second"]);
    } else {
      _isLoading = false;
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  Future<ApiResponseModel> resentDigitalProductOtp({int? orderId}) async {
    ApiResponseModel apiResponse =
        await orderDetailsServiceInterface.resentDigitalProductOtp(orderId!);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
    } else {
      _isLoading = false;
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  Future<ApiResponseModel> verifyDigitalProductOtp(
      {required int orderId, required String otp}) async {
    ApiResponseModel apiResponse = await orderDetailsServiceInterface
        .verifyDigitalProductOtp(orderId, otp);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      Navigator.of(Get.context!).pop();
      _launchUrl(Uri.parse(
          '${AppConstants.baseUrl}${AppConstants.otpVerificationForDigitalProduct}?order_details_id=$orderId&otp=$otp&guest_id=1&action=download'));
    } else {
      _isLoading = false;
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  void productDownload(
      {required String url,
      required String fileName,
      required int index,
      bool isIos = false}) async {
    _isDownloaodLoading = true;
    _downloaodIndex = index;
    notifyListeners();

    var status = await Permission.storage.status;
    if (!status.isGranted) {
      await Permission.storage.request();
    }

    var selectedFolderType = AndroidFolderType.download;
    final subFolderPathCtrl = TextEditingController();

    List<String> fileTypes = [
      '.txt',
      '.jpg',
      '.jpeg',
      '.png',
      '.gif',
      '.bmp',
      '.webp',
      '.mp3',
      '.wav',
      '.ogg',
      '.m4a',
      '.aac',
      '.mp4',
      '.avi',
      '.mkv',
      '.webm',
      '.3gp',
      '.pdf',
      '.doc'
    ];

    if (isIos) {
      HttpClientResponse apiResponse =
          await orderDetailsServiceInterface.productDownload(url);
      if (apiResponse.statusCode == 200) {
        List<int> downloadData = [];
        Directory downloadDirectory;

        if (Platform.isIOS) {
          downloadDirectory = await getApplicationDocumentsDirectory();
        } else {
          downloadDirectory = Directory('/storage/emulated/0/Download');
          if (!await downloadDirectory.exists())
            downloadDirectory = (await getExternalStorageDirectory())!;
        }

        String filePathName = "${downloadDirectory.path}/$fileName";
        File savedFile = File(filePathName);
        bool fileExists = await savedFile.exists();

        if (fileExists) {
          ScaffoldMessenger.of(Get.context!).showSnackBar(SnackBar(
              content: Text(
                  getTranslated('file_already_downloaded', Get.context!) ??
                      'File already downloaded')));
        } else {
          apiResponse.listen((d) => downloadData.addAll(d), onDone: () {
            savedFile.writeAsBytes(downloadData);
          });
          showCustomSnackBarWidget(
              getTranslated('product_downloaded_successfully', Get.context!),
              Get.context!,
              snackBarType: SnackBarType.success);
        }
        _isDownloaodLoading = false;
        await OpenFile.open(filePathName);
        Navigator.of(Get.context!).pop();
      } else {
        _isDownloaodLoading = false;
        showCustomSnackBarWidget(
            getTranslated('product_download_failed', Get.context!),
            Get.context!,
            snackBarType: SnackBarType.warning);
        Navigator.of(Get.context!).pop();
      }
    } else {
      String? task;
      // flutter_downloader writes through MediaStore on Android, where this
      // IS the right savedDir and `saveInPublicStorage` is what makes it
      // land in the user's Downloads. Neither applies on iOS: that directory
      // does not exist and the flag is Android-only — and both call sites
      // take this branch (`isIos` defaults to false and nothing passes it),
      // so a digital product had no working download path on iOS at all.
      Directory downloadDirectory = Platform.isAndroid
          ? Directory('/storage/emulated/0/Download')
          : await getApplicationDocumentsDirectory();
      String filePathName = "${downloadDirectory.path}/$fileName";
      File savedFile = File(filePathName);
      bool fileExists = await savedFile.exists();

      if (fileExists) {
        showCustomSnackBarWidget(
            getTranslated('file_already_downloaded', Get.context!),
            Get.context!,
            snackBarType: SnackBarType.warning);
      } else {
        task = await FlutterDownloader.enqueue(
          url: url,
          savedDir: downloadDirectory.path,
          fileName: fileName,
          showNotification: true,
          saveInPublicStorage: Platform.isAndroid,
          openFileFromNotification: true,
        );

        if (task != null) {
          showCustomSnackBarWidget(
              getTranslated('product_downloaded_successfully', Get.context!),
              Get.context!,
              snackBarType: SnackBarType.success);

          if (!fileTypes.contains(getFileExtension(fileName))) {
            await openFileManager(
              androidConfig: AndroidConfig(
                folderType: selectedFolderType,
              ),
              iosConfig: IosConfig(
                folderPath: subFolderPathCtrl.text.trim(),
              ),
            );
          }
        } else {
          showCustomSnackBarWidget(
              getTranslated('product_download_failed', Get.context!),
              Get.context!,
              snackBarType: SnackBarType.error);
        }
      }
      _isDownloaodLoading = false;
    }

    notifyListeners();
  }

  String getFileExtension(String fileName) {
    if (fileName.contains('.')) {
      return '.${fileName.split('.').last}';
    }
    return '';
  }

  Future<void> setOrderReviewExpanded(int index, bool status) async {
    if (status) {
      final reviewController =
          Provider.of<ReviewController>(Get.context!, listen: false);
      reviewController.orderWiseReview = null;
    }

    if (_orderDetails != null) {
      for (int i = 0; i < _orderDetails!.length; i++) {
        if (i == index) {
          _orderDetails![i].isExpanded = status;
        } else {
          _orderDetails![i].isExpanded = false;
        }
      }
    }
    notifyListeners();
  }

  Future<void> requestPermissions() async {
    var status = await Permission.storage.status;
    if (!status.isGranted) {
      await Permission.storage.request();
    }
  }

  bool isOfflineChecked = false;
  bool isCODChecked = false;
  bool isWalletChecked = false;

  int _paymentMethodIndex = -1;
  int get paymentMethodIndex => _paymentMethodIndex;

  void setOfflineChecked(String type, {bool notify = true}) {
    if (type == 'offline') {
      isOfflineChecked = !isOfflineChecked;
      isCODChecked = false;
      isWalletChecked = false;
      _paymentMethodIndex = -1;
      setOfflinePaymentMethodSelectedIndex(
          0,
          Provider.of<CheckoutController>(Get.context!, listen: false)
              .offlinePaymentModel,
          notify: false);
    } else if (type == 'cod') {
      isCODChecked = !isCODChecked;
      isOfflineChecked = false;
      isWalletChecked = false;
      _paymentMethodIndex = -1;
      Provider.of<CheckoutController>(Get.context!, listen: false)
          .setOfflineChecked('cod');
    } else if (type == 'wallet') {
      isWalletChecked = !isWalletChecked;
      isOfflineChecked = false;
      isCODChecked = false;
      _paymentMethodIndex = -1;
      Provider.of<CheckoutController>(Get.context!, listen: false)
          .setOfflineChecked('wallet');
    }

    if (notify) {
      notifyListeners();
    }
  }

  String selectedDigitalPaymentMethodName = '';

  void setDigitalPaymentMethodName(int index, String name) {
    _paymentMethodIndex = index;
    selectedDigitalPaymentMethodName = name;
    isCODChecked = false;
    isWalletChecked = false;
    isOfflineChecked = false;
    notifyListeners();
  }

  List<TextEditingController> inputFieldControllerList = [];
  List<String?> keyList = [];
  int offlineMethodSelectedIndex = -1;
  int offlineMethodSelectedId = 0;
  String offlineMethodSelectedName = '';

  void setOfflinePaymentMethodSelectedIndex(
      int index, OfflinePaymentModel? offlinePaymentModel,
      {bool notify = true}) {
    keyList = [];
    inputFieldControllerList = [];
    offlineMethodSelectedIndex = index;
    if (offlinePaymentModel != null &&
        offlinePaymentModel.offlineMethods != null &&
        offlinePaymentModel.offlineMethods!.isNotEmpty) {
      offlineMethodSelectedId =
          offlinePaymentModel.offlineMethods![offlineMethodSelectedIndex].id!;
      offlineMethodSelectedName = offlinePaymentModel
          .offlineMethods![offlineMethodSelectedIndex].methodName!;
    }

    if (offlinePaymentModel!.offlineMethods != null &&
        offlinePaymentModel.offlineMethods!.isNotEmpty &&
        offlinePaymentModel
            .offlineMethods![index].methodInformations!.isNotEmpty) {
      for (int i = 0;
          i <
              offlinePaymentModel
                  .offlineMethods![index].methodInformations!.length;
          i++) {
        inputFieldControllerList.add(TextEditingController());
        keyList.add(offlinePaymentModel
            .offlineMethods![index].methodInformations![i].customerInput);
      }
    }
    if (notify) {
      notifyListeners();
    }
  }

  Future<ApiResponseModel> duePaymentByCod(
      int orderId, String paymentMethod, String? bringChangeAmount) async {
    _isLoading = true;
    notifyListeners();
    ApiResponseModel apiResponse = await orderDetailsServiceInterface
        .duePaymentByCod(orderId, paymentMethod, bringChangeAmount);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      getOrderDetails(orderId.toString());
      getOrderFromOrderId(orderId.toString());
      _isLoading = false;
    } else {
      _isLoading = false;
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  Future<ApiResponseModel> duePaymentByDigitalPayment(
      int orderId,
      String paymentMethod,
      String? guestId,
      String? orderDuePaymentNote) async {
    _isLoading = true;
    notifyListeners();
    ApiResponseModel apiResponse =
        await orderDetailsServiceInterface.duePaymentByDigitalPayment(
            orderId,
            paymentMethod,
            guestId,
            orderDuePaymentNote,
            Provider.of<SplashController>(Get.context!, listen: false)
                .myCurrency
                ?.code);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      RouterHelper.getDigitalPaymentScreenRoute(
        url: apiResponse.response?.data['redirect_link'] ?? '',
        fromWallet: false,
        orderId: orderId.toString(),
        action: RouteAction.pushReplacement,
      );

      getOrderDetails(orderId.toString());
      getOrderFromOrderId(orderId.toString());
      _isLoading = false;
    } else {
      _isLoading = false;
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  Future<ApiResponseModel> duePaymentByWallet(
      int orderId, String paymentMethod) async {
    _isLoading = true;
    notifyListeners();
    ApiResponseModel apiResponse = await orderDetailsServiceInterface
        .duePaymentByWallet(orderId, paymentMethod);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      getOrderDetails(orderId.toString());
      getOrderFromOrderId(orderId.toString());
      _isLoading = false;
    } else {
      _isLoading = false;
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  Future<ApiResponseModel> duePaymentByOfflinePayment(int orderId,
      String paymentMethod, String? orderDueNote, String? methodId) async {
    _isLoading = true;
    notifyListeners();
    ApiResponseModel apiResponse =
        await orderDetailsServiceInterface.duePaymentByOfflinePayment(
            orderId, paymentMethod, orderDueNote, methodId);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      getOrderDetails(orderId.toString());
      getOrderFromOrderId(orderId.toString());
      _isLoading = false;
    } else {
      _isLoading = false;
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }
}

Future<void> _launchUrl(Uri url) async {
  if (!await launchUrl(url, mode: LaunchMode.externalApplication)) {
    throw 'Could not launch $url';
  }
}
