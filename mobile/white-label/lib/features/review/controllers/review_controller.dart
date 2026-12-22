import 'dart:io';
import 'package:flutter/material.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/data/model/response_model.dart';
import 'package:syriapharmacy/features/order_details/controllers/order_details_controller.dart';
import 'package:syriapharmacy/features/review/domain/models/review_body.dart';
import 'package:syriapharmacy/features/review/domain/models/review_model.dart';
import 'package:syriapharmacy/features/review/domain/models/review_response_model.dart';
import 'package:syriapharmacy/features/review/domain/services/review_service_interface.dart';
import 'package:syriapharmacy/helper/api_checker.dart';
import 'package:syriapharmacy/helper/image_size_checker.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/main.dart';
import 'package:http/http.dart' as http;
import 'package:image_picker/image_picker.dart';
import 'package:provider/provider.dart';

class ReviewController extends ChangeNotifier {
  final ReviewServiceInterface reviewServiceInterface;
  ReviewController({required this.reviewServiceInterface});

  List<ReviewModel>? _reviewList;
  List<ReviewModel>? get reviewList => _reviewList;
  int _rating = 0;
  bool _isLoading = false;
  String? _errorText;
  bool _hasConnection = true;

  int get rating => _rating;
  bool get isLoading => _isLoading;
  String? get errorText => _errorText;
  bool get hasConnection => _hasConnection;

  ReviewModel? _deliveryManReview;
  ReviewModel? get deliveryManReview => _deliveryManReview;

  ReviewResponseModel? _reviewResponse;
  int _currentPage = 1;
  int _totalReviews = 0;
  String? _productSlug;

  ReviewResponseModel? get reviewResponse => _reviewResponse;
  int get currentPage => _currentPage;
  int get totalReviews => _totalReviews;
  String? get averageRating => _reviewResponse?.averageRating;

  int getStarCount(int star) {
    return _reviewResponse?.groupWiseRating
            ?.firstWhere((g) => g.rating == star,
                orElse: () => GroupWiseRating())
            .total ??
        0;
  }

  Future<void> getReviewList(int offset, {String? productSlug}) async {
    if (productSlug != null) {
      _productSlug = productSlug;
    }

    if (offset == 1) {
      _reviewList = null;
      _reviewResponse = null;
    }

    _isLoading = true;
    notifyListeners();

    ApiResponseModel reviewResponse = await reviewServiceInterface.get(
      _productSlug.toString(),
      offset: offset,
      limit: 10,
    );

    if (reviewResponse.response != null &&
        reviewResponse.response!.statusCode == 200) {
      final parsed =
          ReviewResponseModel.fromJson(reviewResponse.response!.data);

      _reviewResponse = parsed;
      _totalReviews = parsed.totalSize ?? 0;
      _currentPage = offset;

      if (offset == 1) {
        _reviewList = parsed.reviews ?? [];
      } else {
        _reviewList = [...?_reviewList, ...?parsed.reviews];
      }

      _reviewList!.sort((a, b) =>
          DateTime.parse(b.createdAt!).compareTo(DateTime.parse(a.createdAt!)));
    } else {
      ApiChecker.checkApi(reviewResponse);
    }

    _isLoading = false;
    notifyListeners();
  }

  Future<ResponseModel> submitReview(
      ReviewBody reviewBody, List<File> files, bool update) async {
    _isLoading = true;
    notifyListeners();
    // The upload, and the two `Get.context!` dereferences in the success
    // branch, were all unguarded (OI-043): a throw left `_isLoading` true for
    // the rest of the session.
    ResponseModel responseModel;
    try {
      final http.StreamedResponse response =
          await reviewServiceInterface.submitReview(reviewBody, files, update);
      if (response.statusCode == 200) {
        _clearReviewImages();
        _rating = 0;
        responseModel = ResponseModel(_submittedMessage(), true);
        _errorText = null;
      } else {
        responseModel = ResponseModel(
            '${response.statusCode} ${response.reasonPhrase}', false);
      }
    } catch (error) {
      debugPrint('review upload failed (${error.runtimeType})');
      responseModel = ResponseModel('something_went_wrong', false);
    } finally {
      _isLoading = false;
    }
    notifyListeners();
    return responseModel;
  }

  /// Shows a message, resolving the context at the point of use.
  ///
  /// Deliberately a separate synchronous method: a `BuildContext` held in a
  /// local across an `await` is what `use_build_context_synchronously` warns
  /// about, and the warning is right — the tree may be gone by then. Read it
  /// here, use it here, or do nothing.
  void _clearReviewImages() {
    final context = Get.context;
    if (context == null) return;
    Provider.of<OrderDetailsController>(context, listen: false).reviewImages =
        [];
  }

  String _submittedMessage() {
    final context = Get.context;
    if (context == null) return 'Review submitted successfully';
    return '${getTranslated('Review submitted successfully', context)}';
  }

  ReviewModel? orderWiseReview;
  Future<void> getOrderWiseReview(String productId, String orderId,
      {bool showLoading = false}) async {
    if (showLoading) {
      _isLoading = true;
      notifyListeners();
    }
    ApiResponseModel reviewResponse =
        await reviewServiceInterface.getOrderWiseReview(productId, orderId);
    if (reviewResponse.response != null &&
        reviewResponse.response!.statusCode == 200 &&
        reviewResponse.response?.data is! List) {
      orderWiseReview = null;
      orderWiseReview = ReviewModel.fromJson(reviewResponse.response?.data);
    } else if (reviewResponse.response?.data is List) {
      orderWiseReview = null;
    } else {
      ApiChecker.checkApi(reviewResponse);
    }
    if (showLoading) {
      _isLoading = false;
    }
    notifyListeners();
  }

  Future<void> deleteOrderWiseReviewImage(
      String id, String name, String productId, String orderId) async {
    ApiResponseModel reviewResponse =
        await reviewServiceInterface.deleteOrderWiseReviewImage(id, name);
    if (reviewResponse.response != null &&
        reviewResponse.response!.statusCode == 200) {
      getOrderWiseReview(productId, orderId);
    } else {
      ApiChecker.checkApi(reviewResponse);
    }
    notifyListeners();
  }

  Future<void> getDeliveryManReview({required String orderId}) async {
    _hasConnection = true;
    ApiResponseModel reviewResponse =
        await reviewServiceInterface.getDeliveryManReview(orderId);
    if (reviewResponse.response != null &&
        reviewResponse.response!.statusCode == 200) {
      _deliveryManReview = null;
      _deliveryManReview = ReviewModel.fromJson(reviewResponse.response?.data);
    } else {
      ApiChecker.checkApi(reviewResponse);
    }
    notifyListeners();
  }

  Future<ResponseModel> submitDeliveryManReview(
      {required String orderId, required String comment}) async {
    _isLoading = true;
    notifyListeners();
    ApiResponseModel apiResponseModel = await reviewServiceInterface
        .submitDeliveryManReview(orderId, comment, _rating.toString());
    ResponseModel responseModel;
    if (apiResponseModel.response.statusCode == 200) {
      Provider.of<OrderDetailsController>(Get.context!, listen: false)
          .reviewImages = [];
      _rating = 0;
      responseModel = ResponseModel(
          '${getTranslated('Review submitted successfully', Get.context!)}',
          true);
      _errorText = null;
      notifyListeners();
    } else {
      responseModel = ResponseModel(
          '${apiResponseModel.response.statusCode} ${apiResponseModel.response.reasonPhrase}',
          false);
    }
    _isLoading = false;
    notifyListeners();
    return responseModel;
  }

  void removePrevReview() {
    _reviewList = null;
  }

  void setErrorText(String? error) {
    _errorText = error;
    notifyListeners();
  }

  void removeData() {
    _errorText = null;
    _rating = 0;
    notifyListeners();
  }

  void setRating(int rate, {bool isUpdate = true}) {
    _rating = rate;

    if (isUpdate) {
      notifyListeners();
    }
  }

  XFile? _imageFile;
  XFile? get imageFile => _imageFile;
  List<XFile?> _refundImage = [];
  List<XFile?> get refundImage => _refundImage;
  List<File> reviewImages = [];
  void pickImage(bool isRemove, {bool fromReview = false}) async {
    if (isRemove) {
      _imageFile = null;
      _refundImage = [];
      reviewImages = [];
    } else {
      final imageFile = await ImageValidationHelper.validateAndPickImage(
        source: ImageSource.gallery,
        context: Get.context!,
      );

      if (imageFile != null) {
        if (fromReview) {
          reviewImages.add(File(imageFile.path));
        } else {
          _refundImage.add(imageFile);
        }
      }
    }
    notifyListeners();
  }

  void initReviewImage() {
    reviewImages = [];
  }

  void removeImage(int index, {bool fromReview = false}) {
    if (fromReview) {
      reviewImages.removeAt(index);
    } else {
      _refundImage.removeAt(index);
    }
    notifyListeners();
  }

  /// Drops the reviews this shopper fetched and any review they were writing
  /// (SEC-9).
  void resetForNewSession() {
    _reviewList = null;
    _reviewResponse = null;
    _deliveryManReview = null;
    _rating = 0;
    _errorText = null;
    _isLoading = false;
    _hasConnection = true;
    notifyListeners();
  }

}
