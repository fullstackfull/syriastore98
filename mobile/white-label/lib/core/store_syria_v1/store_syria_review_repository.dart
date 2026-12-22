import 'dart:convert';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/review/domain/models/review_body.dart';
import 'package:syriapharmacy/features/review/domain/repositories/review_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` product-REVIEW adapter.
///
/// Config-selected implementation behind `ReviewRepositoryInterface` (it EXTENDS
/// the legacy [ReviewRepository]), wired only when the merchant document selects
/// `api.backend == 'store_syria_v1'`; the legacy 6amMart adapter is the default.
///
/// Overrides the two product-review methods onto the v1 contract:
///  * `get(productId)` → `GET api/v1/{slug}/products/{id}/reviews`
///    (`{reviews:[{id,rating_no,title,description,username,verified_purchase}],
///    count, average_rating}`) translated into the legacy
///    `ReviewResponseModel` body (`{total_size, average_rating, reviews:[{id,
///    rating, comment, status, customer:{name}}]}`);
///  * `submitReview(body,…)` → `POST api/v1/{slug}/products/{id}/reviews`
///    (`{rating_no, title, description}`), synthesising the
///    `http.StreamedResponse` the controller consumes (200 ⇒ success; a v1
///    refusal — e.g. the server-side `ReviewEligibility` gate — becomes a
///    non-200 whose `reasonPhrase` carries the message).
///
/// FIDELITY LIMITS (GAP-V1-07, degraded-but-honest):
///  * the legacy review has a `comment` but NO title; v1 requires a title, so a
///    short title is derived from the comment (never fabricated metadata);
///  * review IMAGES (the legacy multipart `fileUpload[]`) have no v1 door and
///    are ignored;
///  * the legacy ORDER-WISE flows (`getOrderWiseReview`, update,
///    `deleteOrderWiseReviewImage`) and the DELIVERY-MAN review have no v1
///    equivalent and stay on the inherited legacy adapter.
class StoreSyriaReviewRepository extends ReviewRepository {
  StoreSyriaReviewRepository({
    required super.dioClient,
    required this.sharedPreferences,
    required this.client,
  });

  final SharedPreferences sharedPreferences;
  final StoreSyriaV1Client client;

  String _token() =>
      sharedPreferences.getString(AppConstants.userLoginToken) ?? '';

  @override
  Future<ApiResponseModel> get(String productID,
      {int offset = 1, int limit = 10}) async {
    try {
      final env =
          await client.get('products/$productID/reviews', token: _token());
      if (!env.ok) {
        return ApiResponseModel.withError(
            env.message.isNotEmpty ? env.message : 'Could not load reviews.');
      }
      final raw = env.data['reviews'];
      final reviews = (raw is List ? raw : const <dynamic>[])
          .whereType<Map>()
          .map((r) => _toLegacyReview(r.cast<String, dynamic>()))
          .toList();

      return ApiResponseModel.withSuccess(Response(
        requestOptions: RequestOptions(path: 'store_syria_v1'),
        statusCode: 200,
        data: <String, dynamic>{
          'total_size': env.data['count'] ?? reviews.length,
          'average_rating': env.data['average_rating'],
          'reviews': reviews,
        },
      ));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  Map<String, dynamic> _toLegacyReview(Map<String, dynamic> r) {
    final title = (r['title'] ?? '').toString().trim();
    final description = (r['description'] ?? '').toString();
    final comment = title.isNotEmpty ? '$title — $description' : description;
    return <String, dynamic>{
      'id': r['id'],
      'rating': r['rating_no'],
      'comment': comment,
      'status': 1,
      'customer': <String, dynamic>{'name': r['username']},
    };
  }

  @override
  Future<http.StreamedResponse> submitReview(
      ReviewBody reviewBody, List<File> files, bool update) async {
    final productId = reviewBody.productId ?? '';
    final comment = (reviewBody.comment ?? '').trim();
    final title = comment.isEmpty
        ? 'Review'
        : (comment.length <= 60 ? comment : '${comment.substring(0, 57)}...');
    final ratingRaw = reviewBody.rating ?? '';
    final rating = int.tryParse(ratingRaw) ?? ratingRaw;

    try {
      final env = await client
          .post('products/$productId/reviews', token: _token(), body: {
        'rating_no': rating,
        'title': title,
        'description': comment,
      });
      if (env.ok) {
        return _streamed({'message': env.message}, 200);
      }
      return _streamed({'message': env.message}, 400,
          reason: env.message.isNotEmpty ? env.message : 'Bad Request');
    } catch (e) {
      return _streamed(
          {'message': ApiErrorHandler.getMessage(e).toString()}, 400,
          reason: 'Error');
    }
  }

  http.StreamedResponse _streamed(Map<String, dynamic> body, int status,
          {String? reason}) =>
      http.StreamedResponse(
        Stream.value(utf8.encode(jsonEncode(body))),
        status,
        reasonPhrase: reason ?? (status == 200 ? 'OK' : 'Bad Request'),
      );

  static StoreSyriaReviewRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaReviewRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
