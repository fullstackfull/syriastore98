import 'dart:io';
import 'dart:math';
import 'package:dio/dio.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/api_response_cache.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/utill/app_constants.dart';
import 'package:path_provider/path_provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:path/path.dart' as path;

class DioClient {
  final String baseUrl;
  final LoggingInterceptor loggingInterceptor;
  final SharedPreferences sharedPreferences;

  Dio? dio;
  String? token;
  String? countryCode;

  DioClient(
    this.baseUrl,
    Dio? dioC, {
    required this.loggingInterceptor,
    required this.sharedPreferences,
    ApiResponseCache? cache,
  }) {
    this.cache = cache ?? ApiResponseCache(prefs: sharedPreferences);
    _current = this.cache;
    token = sharedPreferences.getString(AppConstants.userLoginToken);
    countryCode = sharedPreferences.getString(AppConstants.countryCode) ??
        AppConstants.languages[0].countryCode;

    // A stable per-installation id. Without it a signed-out shopper's analytics identity fell
    // back to a network hash that rotates daily — the same person counted as a new visitor every
    // morning, and experiment bucketing wobbled with them. Minted once, kept for the install's
    // life, carries nothing about the person.
    _clientId = sharedPreferences.getString(AppConstants.analyticsClientId) ?? _mintClientId();
    dio = dioC ?? Dio();
    dio
      ?..options.baseUrl = baseUrl
      ..options.connectTimeout = const Duration(seconds: 60)
      ..options.receiveTimeout = const Duration(seconds: 60)
      ..httpClientAdapter
      ..options.headers = _headers();
    dio!.interceptors.add(loggingInterceptor);
  }

  void updateHeader(String? token, String? countryCode) {
    this.token = token ?? this.token;
    this.countryCode = countryCode ?? this.countryCode;
    dio!.options.headers = _headers();
  }

  /// Every request's headers, built in one place.
  ///
  /// Built once rather than written twice because the second copy — the one [updateHeader] wrote
  /// after a login — was missing `Accept`, so the app's headers quietly changed the moment a
  /// customer signed in.
  ///
  /// `X-Platform` and `X-App-Version` are what the shop's Monitoring panels, the Analytics
  /// visitor context and the Developer Portal's deprecation checks all read to tell one release
  /// from another. Without them every request from the app is an anonymous client: the version
  /// table is empty, and "the crashes are all on 2.0.1" is a question nothing can answer.
  Map<String, String> _headers() => {
        'Content-Type': 'application/json; charset=UTF-8',
        'Authorization': 'Bearer $token',
        'Accept': 'application/json',
        'X-Platform': Platform.isIOS ? 'ios' : 'android',
        'X-App-Version': AppConstants.appVersion,
        'X-Client-Id': _clientId,
        AppConstants.langKey: _language,
      };

  late final String _clientId;

  String _mintClientId() {
    final random = Random.secure();
    final id = List.generate(32, (_) => random.nextInt(16).toRadixString(16)).join();
    sharedPreferences.setString(AppConstants.analyticsClientId, id);
    return id;
  }

  /// The `lang` header carries the LANGUAGE code — the backend sets its locale from it, and
  /// everything localized keys on `ar`/`en`: DB catalog translations, translate() strings, and
  /// the theme's per-field `_ar` overrides. This used to send the country code (`sa`), which
  /// matched none of them. Read from prefs on every request so a language switch applies
  /// immediately rather than after a restart.
  String get _language =>
      sharedPreferences.getString(AppConstants.languageCode) ??
      AppConstants.languages[0].languageCode ??
      'en';

  /// Response cache of the public catalogue endpoints (memory + disk, request
  /// de-duplication, session epoch); see [ApiResponseCache].
  late final ApiResponseCache cache;

  // The cache of the app's single client, for the static `clearMemoryCache()`
  // that screens call without a client in hand.
  static ApiResponseCache? _current;

  /// Fetches the cache lifetime the backend publishes (milliseconds).
  Future<int?> _fetchCacheDurationMs() async {
    final response = await dio!.get(AppConstants.cacheDurationUri);
    if (response.statusCode == 200 && response.data != null) {
      return int.tryParse(response.data.toString());
    }
    return null;
  }

  final List<String> _cacheableEndpoints = [
    '/api/v1/categories',
    '/api/v1/brands',
    '/api/v1/banners',
    '/api/v1/business-pages',
    '/api/v1/theme/version',
    '/api/v1/seller/list/all',
    '/api/v1/products/featured',
    '/api/v1/products/best-sellings',
    '/api/v1/products/latest',
    '/api/v1/deals/featured',
    '/api/v1/flash-deals',
    '/api/v1/dealsoftheday/deal-of-the-day',
    '/api/v1/products/clearance-sale',
    '/api/v1/products/home-categories',
    '/api/v1/products/discounted-product'
  ];

  bool _shouldCache(String uri) {
    for (var endpoint in _cacheableEndpoints) {
      if (uri.contains(endpoint)) return true;
    }
    return false;
  }

  String _normalizeCacheKey(String uri, Map<String, dynamic>? queryParameters) {
    try {
      final parsedUri = Uri.parse(uri);
      final queryMap = <String, String>{};

      parsedUri.queryParameters.forEach((key, value) {
        if (value.isNotEmpty) queryMap[key] = value;
      });

      if (queryParameters != null) {
        queryParameters.forEach((key, value) {
          if (value != null) queryMap[key] = value.toString();
        });
      }

      final sortedKeys = queryMap.keys.toList()..sort();
      final sortedParams = sortedKeys.map((k) => '$k=${queryMap[k]}').join('&');

      final baseKey = sortedParams.isEmpty ? parsedUri.path : '${parsedUri.path}?$sortedParams';
      return '$baseKey#$_language';
    } catch (_) {
      return '${uri + (queryParameters?.toString() ?? '')}#$_language';
    }
  }

  Future<Response> get(
    String uri, {
    Map<String, dynamic>? queryParameters,
    Options? options,
    CancelToken? cancelToken,
    ProgressCallback? onReceiveProgress,
  }) async {
    final bool canCache = _shouldCache(uri);
    final String cacheKey = _normalizeCacheKey(uri, queryParameters);
    final int epoch = cache.epoch;

    if (canCache) {
      // The backend publishes the cache lifetime; asked once per session.
      await cache.ensureTtl(_fetchCacheDurationMs);

      final cached = cache.read(cacheKey, uri: uri);
      if (cached != null) return cached;
    }

    Future<Response> doFetch() async {
      var response = await dio!.get(
        uri,
        queryParameters: queryParameters,
        options: options,
        cancelToken: cancelToken,
        onReceiveProgress: onReceiveProgress,
      );

      if (canCache) cache.write(cacheKey, response, epoch: epoch);

      return response;
    }

    try {
      if (canCache) return await cache.share(cacheKey, doFetch);
      return await doFetch();
    } on SocketException catch (e) {
      throw SocketException(e.toString());
    } on FormatException catch (_) {
      throw const FormatException("Unable to process the data");
    } catch (e) {
      rethrow;
    }
  }

  Future<Response> getDownload(
    String uri, {
    Map<String, dynamic>? queryParameters,
    Options? options,
    CancelToken? cancelToken,
    ProgressCallback? onReceiveProgress,
    String? filePath,
  }) async {
    final directory = await getApplicationDocumentsDirectory();
    final filePath = path.join(directory.path, 'order.pdf');
    try {
      var response = await dio!.download(uri, filePath);
      return response;
    } on SocketException catch (e) {
      throw SocketException(e.toString());
    } on FormatException catch (_) {
      throw const FormatException("Unable to process the data");
    } catch (e) {
      rethrow;
    }
  }

  Future<Response> post(
    String uri, {
    data,
    Map<String, dynamic>? queryParameters,
    Options? options,
    CancelToken? cancelToken,
    ProgressCallback? onSendProgress,
    ProgressCallback? onReceiveProgress,
  }) async {
    try {
      var response = await dio!.post(
        uri,
        data: data,
        queryParameters: queryParameters,
        options: options,
        cancelToken: cancelToken,
        onSendProgress: onSendProgress,
        onReceiveProgress: onReceiveProgress,
      );
      return response;
    } on FormatException catch (_) {
      throw const FormatException("Unable to process the data");
    } catch (e) {
      rethrow;
    }
  }

  Future<Response> put(
    String uri, {
    data,
    Map<String, dynamic>? queryParameters,
    Options? options,
    CancelToken? cancelToken,
    ProgressCallback? onSendProgress,
    ProgressCallback? onReceiveProgress,
  }) async {
    try {
      var response = await dio!.put(
        uri,
        data: data,
        queryParameters: queryParameters,
        options: options,
        cancelToken: cancelToken,
        onSendProgress: onSendProgress,
        onReceiveProgress: onReceiveProgress,
      );
      return response;
    } on FormatException catch (_) {
      throw const FormatException("Unable to process the data");
    } catch (e) {
      rethrow;
    }
  }

  Future<Response> delete(
    String uri, {
    data,
    Map<String, dynamic>? queryParameters,
    Options? options,
    CancelToken? cancelToken,
  }) async {
    try {
      var response = await dio!.delete(
        uri,
        data: data,
        queryParameters: queryParameters,
        options: options,
        cancelToken: cancelToken,
      );
      return response;
    } on FormatException catch (_) {
      throw const FormatException("Unable to process the data");
    } catch (e) {
      rethrow;
    }
  }

  /// Ends the signed-in session for this client (logout, an authentication
  /// failure, a deleted account): forgets the bearer token so the next request
  /// goes out like a fresh install's (`Bearer null`, the guest baseline), and
  /// drops every cached response and in-flight request fetched while signed in.
  void clearSession() {
    token = null;
    dio!.options.headers = _headers();
    cache.endSession();
  }

  static void clearMemoryCache() {
    _current?.clearMemory();
  }

  void clearDiskCache() => cache.clearDisk();
}
