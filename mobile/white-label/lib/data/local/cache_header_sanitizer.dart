import 'dart:convert';

/// Request headers that carry credentials and must never be persisted.
const Set<String> _credentialHeaders = <String>{
  'authorization',
  'proxy-authorization',
  'cookie',
  'set-cookie',
};

/// Serialises request headers for the local cache table, without credentials.
///
/// `DataSyncRepo` stores the headers a response was fetched with next to the
/// response body. The bearer token used to be written there in plaintext for
/// every cached catalogue row (the column is never read back by the app), so
/// anyone able to read the SQLite file obtained a live session token. The
/// remaining headers (`lang`, `X-Platform`, `X-App-Version`, ...) are kept for
/// diagnostics.
String encodeCacheHeaders(Map<String, dynamic>? headers) {
  if (headers == null || headers.isEmpty) return '{}';
  final safe = <String, dynamic>{
    for (final entry in headers.entries)
      if (!_credentialHeaders.contains(entry.key.toLowerCase()))
        entry.key: entry.value,
  };
  return jsonEncode(safe);
}
