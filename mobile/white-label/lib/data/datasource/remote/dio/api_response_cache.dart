import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Response cache of [DioClient] for the public catalogue endpoints (API-2).
///
/// It used to be static state inside `DioClient`; as a class it can be tested
/// with an injected clock and a fake network. Behaviour is unchanged:
///
/// * a memory copy answers instantly and does not expire by itself (it lives
///   for the app session or until cleared);
/// * a disk copy (SharedPreferences, keys `api_cache_<key>` and
///   `api_cache_<key>_time`) answers while it is younger than [ttl], is dropped
///   when stale, and is promoted to memory when used;
/// * [ttl] starts at five minutes and is replaced once per session by the
///   number of milliseconds the backend publishes ([ensureTtl]);
/// * only a `200` answer is stored, and only if the session it was fetched in
///   is still the current one ([epoch], SEC-6);
/// * concurrent callers of one key share a single request ([share]).
///
/// Two hardenings over the static version: a corrupt disk copy is a miss
/// (and is removed) instead of an exception on every call, and a response that
/// cannot be written to disk is still served and kept in memory.
class ApiResponseCache {
  ApiResponseCache({
    required SharedPreferences prefs,
    DateTime Function()? now,
  })  : _prefs = prefs,
        _now = now ?? DateTime.now;

  static const String diskPrefix = 'api_cache_';
  static const Duration defaultTtl = Duration(minutes: 5);

  final SharedPreferences _prefs;
  final DateTime Function() _now;

  final Map<String, Response> _memory = {};
  final Map<String, Future<Response>> _inFlight = {};

  Duration _ttl = defaultTtl;
  bool _ttlAsked = false;
  int _epoch = 0;

  /// How long a disk copy stays valid.
  Duration get ttl => _ttl;

  /// Changes whenever a session ends; pass the value read when a request
  /// started to [write] so a late answer for a previous user is discarded.
  int get epoch => _epoch;

  /// Asks the backend for the cache lifetime, once per session. [probe]
  /// returns milliseconds or null; a failure keeps the default and is not
  /// retried.
  Future<void> ensureTtl(Future<int?> Function() probe) async {
    if (_ttlAsked) return;
    _ttlAsked = true;
    try {
      final ms = await probe();
      if (ms != null && ms > 0) _ttl = Duration(milliseconds: ms);
    } catch (_) {
      // keep the default
    }
  }

  /// The cached answer for [key] (memory, then disk), or null.
  Response? read(String key, {required String uri}) {
    final inMemory = _memory[key];
    if (inMemory != null) return inMemory;

    final diskKey = '$diskPrefix$key';
    final data = _prefs.getString(diskKey);
    final storedAt = _prefs.getInt('${diskKey}_time');
    if (data == null || storedAt == null) return null;

    final age = _now().millisecondsSinceEpoch - storedAt;
    if (age >= _ttl.inMilliseconds) {
      _removeDisk(diskKey);
      return null;
    }
    try {
      final response = Response(
        requestOptions: RequestOptions(path: uri),
        data: jsonDecode(data),
        statusCode: 200,
      );
      return _memory[key] = response;
    } on FormatException {
      _removeDisk(diskKey);
      return null;
    }
  }

  /// Stores [response] if it is a `200` fetched during [epoch].
  void write(String key, Response response, {required int epoch}) {
    if (response.statusCode != 200 || epoch != _epoch) return;
    _memory[key] = response;
    try {
      final diskKey = '$diskPrefix$key';
      _prefs.setString(diskKey, jsonEncode(response.data));
      _prefs.setInt('${diskKey}_time', _now().millisecondsSinceEpoch);
    } catch (_) {
      // Not persistable (or storage unavailable): memory still has it.
    }
  }

  /// The request already in flight for [key], if any.
  Future<Response>? pending(String key) => _inFlight[key];

  /// Runs [fetch] unless a request for [key] is already in flight, in which
  /// case that one is awaited instead.
  Future<Response> share(String key, Future<Response> Function() fetch) async {
    final existing = _inFlight[key];
    if (existing != null) return existing;
    final future = fetch();
    _inFlight[key] = future;
    try {
      return await future;
    } finally {
      // A session end may have replaced this entry with a newer request.
      if (identical(_inFlight[key], future)) _inFlight.remove(key);
    }
  }

  void clearMemory() => _memory.clear();

  /// Removes every disk copy; other preference keys are untouched.
  void clearDisk() {
    for (final key in _prefs.getKeys().toList()) {
      if (key.startsWith(diskPrefix)) _prefs.remove(key);
    }
  }

  /// A session ended (logout, 401, account deletion): everything fetched while
  /// it lasted is dropped and late answers are refused.
  void endSession() {
    _epoch++;
    _memory.clear();
    _inFlight.clear();
    clearDisk();
  }

  void _removeDisk(String diskKey) {
    _prefs.remove(diskKey);
    _prefs.remove('${diskKey}_time');
  }
}
