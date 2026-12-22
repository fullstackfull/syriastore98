import 'dart:convert';

import 'package:http/http.dart' as http;

/// Phase 07 (Amendment 04) — client for the Store Syria **`api/v1` customer API**.
///
/// This is the NEW, store-scoped customer contract delivered on the backend
/// branch `claude/phase07-app-builder` (recorded in
/// `docs/integration/API-CONTRACT-MATRIX.md` as the `api/v1` section, with the
/// backend contract test `tests/Contract/CustomerApiV1ContractTest`). It is NOT
/// the legacy 6amMart `/api/v1/...` surface and does not replace it: the Store
/// Syria adapters that use this client are config-selected behind the existing
/// feature interfaces, and the legacy adapters stay intact and default
/// (`.claude/rules/backend-integration.md`).
///
/// Store and base URL come from `MerchantRuntimeConfig` (`apiBaseUrl` +
/// `storeSlug`) — never hard-coded — so each White-Label build talks only to its
/// own authorized store. The backend answers a uniform `{status, message, data}`
/// envelope with HTTP 200 even on a business refusal (`status: 0`, `data.code`),
/// reserving 401 for a genuinely invalid/expired/suspended token; [V1Envelope]
/// mirrors that so a refusal is never mistaken for a transport error.
class V1Envelope {
  V1Envelope({
    required this.httpStatus,
    required this.ok,
    required this.message,
    required this.data,
    this.rawData,
    this.code,
  });

  final int httpStatus;
  final bool ok;
  final String message;

  /// The envelope's `data` when it is a JSON object (the common case). When the
  /// backend returns a top-level JSON ARRAY as `data` (e.g. `delivery_list`),
  /// this is an empty map and [rawData] carries the list — read [rawData] for
  /// list-valued endpoints.
  final Map<String, dynamic> data;

  /// The un-coerced decoded `data` (a Map, a List, or null).
  final dynamic rawData;
  final String? code;

  /// The envelope's `data` as a List when the backend returned a top-level
  /// array (otherwise an empty list).
  List<dynamic> get dataList => rawData is List ? rawData as List : const [];

  bool get isUnauthenticated => httpStatus == 401;
}

class V1TransportException implements Exception {
  V1TransportException(this.message);
  final String message;
  @override
  String toString() => 'V1TransportException: $message';
}

class StoreSyriaV1Client {
  StoreSyriaV1Client({
    required http.Client httpClient,
    required String apiBaseUrl,
    required String storeSlug,
  })  : _http = httpClient,
        _baseUrl = _trimTrailingSlash(apiBaseUrl),
        _slug = storeSlug;

  /// The app's language, so that the store answers in it. Set at start-up.
  static String? Function()? language;

  /// How long to wait for an answer before saying the store was not reached;
  /// without it a dead connection leaves the shopper on a turning circle.
  static const Duration patience = Duration(seconds: 30);

  final http.Client _http;
  final String _baseUrl;
  final String _slug;

  Uri _uri(String path, [Map<String, dynamic>? query]) {
    final base = '$_baseUrl/api/v1/$_slug/$path';
    if (query == null || query.isEmpty) return Uri.parse(base);
    final qp = <String, String>{};
    query.forEach((k, v) {
      if (v != null) qp[k] = '$v';
    });
    return Uri.parse(base).replace(queryParameters: qp.isEmpty ? null : qp);
  }

  Map<String, String> _headers({bool json = false, String? token}) {
    final h = <String, String>{'Accept': 'application/json'};
    if (json) h['Content-Type'] = 'application/json';
    final spoken = language?.call();
    if (spoken != null && spoken.isNotEmpty) h['Accept-Language'] = spoken;
    if (token != null && token.isNotEmpty) h['Authorization'] = 'Bearer $token';
    return h;
  }

  Future<V1Envelope> get(String path,
      {Map<String, dynamic>? query, String? token}) async {
    try {
      final res = await _http
          .get(_uri(path, query), headers: _headers(token: token))
          .timeout(patience);
      return _parse(res);
    } catch (e) {
      throw V1TransportException('GET $path failed: $e');
    }
  }

  Future<V1Envelope> post(String path,
      {Map<String, dynamic>? body, String? token}) async {
    try {
      final res = await _http
          .post(
            _uri(path),
            headers: _headers(json: true, token: token),
            body: jsonEncode(body ?? <String, dynamic>{}),
          )
          .timeout(patience);
      return _parse(res);
    } catch (e) {
      throw V1TransportException('POST $path failed: $e');
    }
  }

  Future<V1Envelope> delete(String path, {String? token}) async {
    try {
      final res = await _http
          .delete(_uri(path), headers: _headers(token: token))
          .timeout(patience);
      return _parse(res);
    } catch (e) {
      throw V1TransportException('DELETE $path failed: $e');
    }
  }

  Future<V1Envelope> put(String path,
      {Map<String, dynamic>? body, String? token}) async {
    try {
      final res = await _http
          .put(
            _uri(path),
            headers: _headers(json: true, token: token),
            body: jsonEncode(body ?? <String, dynamic>{}),
          )
          .timeout(patience);
      return _parse(res);
    } catch (e) {
      throw V1TransportException('PUT $path failed: $e');
    }
  }

  V1Envelope _parse(http.Response res) {
    Map<String, dynamic> decoded;
    try {
      final body = res.body.isEmpty ? '{}' : res.body;
      final parsed = jsonDecode(body);
      decoded = parsed is Map<String, dynamic> ? parsed : <String, dynamic>{};
    } catch (e) {
      throw V1TransportException('non-JSON response (${res.statusCode}): $e');
    }
    final data = decoded['data'];
    final dataMap = data is Map<String, dynamic> ? data : <String, dynamic>{};
    return V1Envelope(
      httpStatus: res.statusCode,
      ok: decoded['status'] == 1,
      message: _message(decoded['message'], dataMap['message']),
      data: dataMap,
      rawData: data,
      code: dataMap['code']?.toString(),
    );
  }

  /// Some refusals say only "fail" on the envelope and give the reason, in the
  /// shopper's language, inside `data`.
  static String _message(dynamic said, dynamic reason) =>
      said == 'fail' && reason is String && reason.isNotEmpty
          ? reason
          : said?.toString() ?? '';

  static String _trimTrailingSlash(String s) =>
      s.endsWith('/') ? s.substring(0, s.length - 1) : s;
}
