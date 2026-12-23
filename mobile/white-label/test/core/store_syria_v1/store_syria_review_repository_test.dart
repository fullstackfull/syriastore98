import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_review_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/review/domain/models/review_body.dart';
import 'package:syriapharmacy/features/review/domain/models/review_response_model.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 product-REVIEW
/// adapter. No network, MockClient. Matches `WishlistReviewController@{reviews,
/// addReview}`.
void main() {
  const base = 'https://api.example.test';
  const slug = 'acme';

  late SharedPreferences prefs;
  late DioClient dioClient;

  setUp(() async {
    SharedPreferences.setMockInitialValues(
        <String, Object>{AppConstants.userLoginToken: 'tok-xyz'});
    prefs = await SharedPreferences.getInstance();
    dioClient = DioClient(base, Dio(),
        loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
  });

  StoreSyriaReviewRepository repoWith(http.Client httpClient) =>
      StoreSyriaReviewRepository(
        dioClient: dioClient,
        sharedPreferences: prefs,
        client: StoreSyriaV1Client(
            httpClient: httpClient, apiBaseUrl: base, storeSlug: slug),
      );

  http.Response envelope(int status, Map<String, dynamic> data,
          {String message = '', int httpStatus = 200}) =>
      http.Response(
          jsonEncode({'status': status, 'message': message, 'data': data}),
          httpStatus,
          headers: {'content-type': 'application/json'});

  test('get maps the v1 reviews list into the ReviewResponseModel body',
      () async {
    late Uri seen;
    final mock = MockClient((req) async {
      seen = req.url;
      expect(req.method, 'GET');
      return envelope(1, {
        'reviews': [
          {
            'id': 5,
            'rating_no': 4,
            'title': 'Good',
            'description': 'Worked well',
            'username': 'Sam',
            'verified_purchase': true,
          },
        ],
        'count': 1,
        'average_rating': 4.0,
      });
    });

    final ApiResponseModel res = await repoWith(mock).get('11');
    expect(res.isSuccess, true);
    expect(seen.path, '/api/v1/$slug/products/11/reviews');

    final model = ReviewResponseModel.fromJson(res.response!.data);
    expect(model.totalSize, 1);
    expect(model.averageRating, '4.0');
    expect(model.reviews!.single.rating, 4);
    expect(model.reviews!.single.comment, 'Good — Worked well');
    expect(model.reviews!.single.customer!.name, 'Sam');
  });

  test(
      'submitReview posts rating_no/title/description with a derived title and '
      'returns a 200 StreamedResponse on success', () async {
    late Map<String, dynamic> body;
    final mock = MockClient((req) async {
      expect(req.method, 'POST');
      expect(req.url.path, '/api/v1/$slug/products/11/reviews');
      body = jsonDecode(req.body) as Map<String, dynamic>;
      return envelope(1, {'review_id': 9, 'verified_purchase': false},
          message: 'Review added.');
    });

    final res = await repoWith(mock).submitReview(
        ReviewBody(productId: '11', comment: 'Worked well', rating: '5'),
        <dynamic>[].cast(),
        false);

    expect(res.statusCode, 200);
    expect(body['rating_no'], 5);
    expect(body['description'], 'Worked well');
    expect(body['title'], 'Worked well'); // short comment used as the title
  });

  test(
      'a v1 eligibility refusal becomes a non-200 StreamedResponse carrying '
      'the message', () async {
    final mock = MockClient((req) async => envelope(0, {'code': 'not_eligible'},
        message: 'Only verified buyers can review.'));

    final res = await repoWith(mock).submitReview(
        ReviewBody(productId: '11', comment: 'x', rating: '5'),
        <dynamic>[].cast(),
        false);

    expect(res.statusCode, 400);
    expect(res.reasonPhrase, 'Only verified buyers can review.');
  });

  test('a v1 refusal on get maps to an error response', () async {
    final mock = MockClient((req) async =>
        envelope(0, {'code': 'not_found'}, message: 'Product not found.'));
    final res = await repoWith(mock).get('11');
    expect(res.isSuccess, false);
    expect(res.response, isNull);
  });
}
