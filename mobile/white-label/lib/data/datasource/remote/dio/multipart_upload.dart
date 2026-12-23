import 'dart:io';

import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';

/// Sends [request] (an `http.MultipartRequest`, built exactly as before) through
/// [client] instead of `request.send()` (API-2).
///
/// Five repositories (profile, review, refund, chat, support) used to open their
/// own `package:http` connection, bypassing everything [DioClient] provides.
/// Only the **transport** moved: the body is still encoded by package:http, so
/// the server receives the same multipart bytes (boundary style, part headers,
/// field and file order) it always did, and the controllers keep reading the same
/// `StreamedResponse`.
///
/// What changes for the server and the app:
/// * the request carries the client's `lang`, `X-Platform`, `X-App-Version` and
///   `X-Client-Id`, goes through its logging interceptor and TLS policy, shares
///   its keep-alive connections, and is subject to its 60 s connect and receive
///   timeouts (the old request had none);
/// * `Authorization` is the caller's, if the request already has one, otherwise
///   `Bearer <the client's token>` - an empty bearer for a guest, as the old
///   `token ?? ''` was (the client's own default would send the text `null`),
///   and no `Get.context` or `Provider` read is needed any more;
/// * `Accept` is **not** sent, as before: a JSON `Accept` can change how the
///   server words a 401 or 422 (JSON instead of a redirect), which is what the
///   dialogs show. Adopt it after checking a staging server.
///
/// The answer is shaped like `request.send()`'s: any HTTP status is an answer,
/// never an exception; the body is the server's own byte stream, untouched; a
/// transport failure surfaces as the underlying [IOException] when Dio wrapped
/// one (offline, TLS, a dropped connection), otherwise as the [DioException]
/// (timeouts are new).
Future<http.StreamedResponse> sendMultipart(
  DioClient client,
  http.MultipartRequest request,
) async {
  // finalize() fixes the boundary and writes it into the content type; it
  // throws first if the request was already sent.
  final Stream<List<int>> body = request.finalize();
  final Response<ResponseBody> response;
  try {
    response = await client.dio!.request<ResponseBody>(
      request.url.toString(),
      data: body,
      options: Options(
        method: request.method,
        responseType: ResponseType.stream,
        validateStatus: (_) => true,
        headers: <String, Object?>{
          ...request.headers,
          Headers.contentLengthHeader: '${request.contentLength}',
          if (!request.headers.keys
              .any((k) => k.toLowerCase() == 'authorization'))
            'Authorization': 'Bearer ${client.token ?? ''}',
          // A null value is not sent (Dio's IO adapter skips it).
          'Accept': null,
        },
      ),
    );
  } on DioException catch (e) {
    final cause = e.error;
    if (cause is IOException) throw cause;
    rethrow;
  }
  final length =
      int.tryParse(response.headers.value(Headers.contentLengthHeader) ?? '');
  return http.StreamedResponse(
    response.data!.stream,
    response.statusCode ?? 0,
    contentLength: length != null && length >= 0 ? length : null,
    request: request,
    headers: <String, String>{
      for (final h in response.headers.map.entries) h.key: h.value.join(','),
    },
    reasonPhrase: response.statusMessage,
  );
}
