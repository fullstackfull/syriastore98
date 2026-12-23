import 'dart:async';
import 'dart:convert';

import 'package:dio/dio.dart';

/// A scripted network for tests: a Dio [HttpClientAdapter] that records every
/// request (headers and body bytes) and answers from a table, so no test ever
/// reaches a real host (CLAUDE.md: no real side effects in tests).
///
/// Unscripted requests answer `200 {"ok":true}`.
class FakeNetwork implements HttpClientAdapter {
  final List<RecordedRequest> requests = [];

  final Map<String, _Reply> _replies = {};
  final Set<String> holdPaths = {};
  final Completer<void> _release = Completer<void>();

  /// Answers [path] (any method) with [status] and [json] (or raw [body]).
  /// Pass `null` for [json] and [body] to answer with an empty body.
  void reply(
    String path, {
    int status = 200,
    Object? json = const {'ok': true},
    String? body,
    String? reason,
    Map<String, List<String>> headers = const {},
  }) =>
      _replies[path] = _Reply(status, json, body, headers, reason);

  /// Answers [path] with raw [bytes] (for example a PDF).
  void replyBytes(String path, List<int> bytes, {int status = 200}) =>
      _replies[path] = _Reply(status, null, null, const {}, null, bytes);

  /// Makes [path] fail at the transport level (no response at all).
  void failWith(String path, DioExceptionType type) =>
      _replies[path] = _Reply.failure(type);

  /// Lets requests held by [holdPaths] continue.
  void release() {
    if (!_release.isCompleted) _release.complete();
  }

  int count(String path, {String? method}) => requests
      .where((r) => r.path == path && (method == null || r.method == method))
      .length;

  RecordedRequest last(String path) => requests.lastWhere((r) => r.path == path,
      orElse: () => throw StateError('no request to $path'));

  @override
  Future<ResponseBody> fetch(RequestOptions options,
      Stream<List<int>>? requestStream, Future<void>? cancelFuture) async {
    final bytes = <int>[];
    if (requestStream != null) {
      await for (final chunk in requestStream) {
        bytes.addAll(chunk);
      }
    }
    requests.add(RecordedRequest(options, bytes));
    final key = requests.last.path;
    if (holdPaths.contains(key)) await _release.future;

    final scripted = _replies[key];
    if (scripted != null && scripted.failure != null) {
      throw DioException(
          requestOptions: options, type: scripted.failure!, error: 'scripted');
    }
    final r = scripted ?? _Reply(200, const {'ok': true}, null, const {}, null);
    if (r.bytes != null) {
      return ResponseBody.fromBytes(r.bytes!, r.status, headers: {
        Headers.contentTypeHeader: ['application/pdf'],
        Headers.contentLengthHeader: ['${r.bytes!.length}'],
      });
    }
    final text = r.body ?? (r.json == null ? '' : jsonEncode(r.json));
    return ResponseBody.fromString(text, r.status,
        statusMessage: r.reason,
        headers: {
          Headers.contentTypeHeader: [Headers.jsonContentType],
          ...r.headers,
        });
  }

  @override
  void close({bool force = false}) {}
}

class _Reply {
  _Reply(this.status, this.json, this.body, this.headers, this.reason,
      [this.bytes])
      : failure = null;
  _Reply.failure(this.failure)
      : status = 0,
        json = null,
        body = null,
        reason = null,
        bytes = null,
        headers = const {};

  final String? reason;
  final List<int>? bytes;

  final int status;
  final Object? json;
  final String? body;
  final Map<String, List<String>> headers;
  final DioExceptionType? failure;
}

class RecordedRequest {
  RecordedRequest(this.options, this.body);

  final RequestOptions options;
  final List<int> body;

  /// The request path; for an absolute URL (Dio.download passes one) only its
  /// path part, so replies and assertions are keyed the same way either way.
  String get path => options.path.startsWith('http')
      ? Uri.parse(options.path).path
      : options.path;
  String get method => options.method;
  Map<String, dynamic> get query => options.queryParameters;

  /// Header lookup, case-insensitive; `null` when absent.
  String? header(String name) {
    for (final e in options.headers.entries) {
      if (e.key.toLowerCase() == name.toLowerCase()) {
        // Dio's IO adapter does not send a header whose value is null.
        return e.value == null ? null : '${e.value}';
      }
    }
    return null;
  }

  String get bodyText => utf8.decode(body, allowMalformed: true);

  /// The body parsed as `multipart/form-data` (throws if it is not).
  ParsedMultipart get multipart => parseMultipart(body, header('content-type'));
}

class MultipartFilePart {
  MultipartFilePart(this.field, this.filename, this.contentType, this.bytes);
  final String field;
  final String filename;
  final String? contentType;
  final List<int> bytes;
}

class ParsedMultipart {
  ParsedMultipart(this.fields, this.files);

  /// Text fields in order; a repeated name appears once per occurrence.
  final List<MapEntry<String, String>> fields;
  final List<MultipartFilePart> files;

  /// Single-valued view of [fields] (the last occurrence wins).
  Map<String, String> get fieldMap => {for (final e in fields) e.key: e.value};

  List<String> allOf(String name) => [
        for (final e in fields)
          if (e.key == name) e.value
      ];
}

/// Minimal `multipart/form-data` reader, enough to assert what an upload sends.
ParsedMultipart parseMultipart(List<int> body, String? contentType) {
  final boundary = RegExp(r'boundary=([^;]+)')
      .firstMatch(contentType ?? '')
      ?.group(1)
      ?.replaceAll('"', '');
  if (boundary == null ||
      !(contentType ?? '').contains('multipart/form-data')) {
    throw StateError('not multipart/form-data: $contentType');
  }
  final delimiter = latin1.encode('--$boundary');
  final fields = <MapEntry<String, String>>[];
  final files = <MultipartFilePart>[];

  List<int> slice(int start, int end) => body.sublist(start, end);
  int indexOf(List<int> pattern, int from) {
    for (var i = from; i <= body.length - pattern.length; i++) {
      var ok = true;
      for (var j = 0; j < pattern.length; j++) {
        if (body[i + j] != pattern[j]) {
          ok = false;
          break;
        }
      }
      if (ok) return i;
    }
    return -1;
  }

  var pos = indexOf(delimiter, 0);
  while (pos >= 0) {
    var start = pos + delimiter.length;
    if (start + 1 < body.length &&
        body[start] == 0x2d &&
        body[start + 1] == 0x2d) {
      break; // closing delimiter
    }
    start += 2; // CRLF after the delimiter
    final next = indexOf(delimiter, start);
    if (next < 0) break;
    final partEnd = next - 2; // CRLF before the next delimiter
    final headerEnd = indexOf(const [13, 10, 13, 10], start);
    final headers = latin1.decode(slice(start, headerEnd));
    final content = slice(headerEnd + 4, partEnd);
    final name = RegExp(r'name="([^"]*)"').firstMatch(headers)?.group(1) ?? '';
    final filename =
        RegExp(r'filename="([^"]*)"').firstMatch(headers)?.group(1);
    final type = RegExp(r'content-type:\s*([^\r\n]+)', caseSensitive: false)
        .firstMatch(headers)
        ?.group(1);
    if (filename != null) {
      files.add(MultipartFilePart(name, filename, type, content));
    } else {
      fields.add(MapEntry(name, utf8.decode(content, allowMalformed: true)));
    }
    pos = next;
  }
  return ParsedMultipart(fields, files);
}
