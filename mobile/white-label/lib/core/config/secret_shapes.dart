// Shapes of secret material, shared by the publishing-identity checker, the
// merchant manifest parser and the message helper (safe_echo.dart).
//
// Pure Dart (no Flutter imports): the generator tools use it.

/// True when [value] holds secret material anywhere inside it: an armoured key
/// (a PEM header), a JWT (also after text), an AWS access key id, a Stripe,
/// GitHub, Slack or Google OAuth secret token, credentials in a URL
/// (`scheme://user:password@host`), a base64 blob of 80 or more characters (a
/// whitespace-separated token of its own) or a base64 block wrapped over several
/// lines. Public client identifiers (Google Maps and Firebase API keys, Facebook
/// ids, Firebase app ids, certificate fingerprints) are not secrets and pass.
/// Never quote the value in a message.
bool looksLikeSecretValue(String value) => _looksLikeSecret(value);

// Every pattern below starts only at the beginning of a run of its characters
// (a lookbehind), so scanning a hostile megabyte of one repeated character stays
// linear instead of retrying from every position.
final RegExp _pemHeader = RegExp(r'(?<!-)-{3,}\s*BEGIN\b');

// header.payload.signature, each part base64url; the header and payload of a
// real token are never a handful of characters.
final RegExp _jwtAnywhere = RegExp(
    r'(?<![A-Za-z0-9_-])eyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*');

// AWS access key ids (long-term AKIA, temporary ASIA), Stripe secret and
// restricted keys and webhook secrets, GitHub, Slack and Google OAuth client
// secrets. A "pk_" Stripe publishable key and an "AIza" Google API key are
// client-side by design and are not listed.
final RegExp _prefixedSecret = RegExp(
    r'(?<![A-Za-z0-9])(?:AKIA|ASIA)[A-Z0-9]{16}(?![A-Za-z0-9])'
    r'|(?<![A-Za-z0-9])(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{10,}'
    r'|(?<![A-Za-z0-9])whsec_[A-Za-z0-9]{16,}'
    r'|\b(?:ghp|gho|ghu|ghs|ghr|github_pat|xox[abprs]|xapp)[_-][A-Za-z0-9_-]{16,}'
    r'|(?<![A-Za-z0-9])GOCSPX-[A-Za-z0-9_-]{20,}');

// scheme://user:password@host (userinfo with a password, before any path).
final RegExp _urlCredentials = RegExp(
    r'(?<![A-Za-z0-9+.-])[A-Za-z][A-Za-z0-9+.-]*://[^\s/?#@:]*:[^\s/?#@]+@');

final RegExp _blobToken = RegExp(r'^[A-Za-z0-9+/_=-]{80,}$');
final RegExp _blobLine = RegExp(r'^[A-Za-z0-9+/=_-]{16,}$');
final RegExp _whitespaceRun = RegExp(r'\s+');
final RegExp _lineBreak = RegExp(r'\r\n|\r|\n');

bool _looksLikeSecret(String s) {
  if (_pemHeader.hasMatch(s) ||
      _jwtAnywhere.hasMatch(s) ||
      _prefixedSecret.hasMatch(s) ||
      _urlCredentials.hasMatch(s)) {
    return true;
  }
  // An unbroken blob, alone or as one token of a longer text ("key <blob>").
  for (final token in s.split(_whitespaceRun)) {
    if (token.length >= 80 && _blobToken.hasMatch(token)) return true;
  }
  return looksLikeBlockSecret(s);
}

/// True when [value] holds a secret that spans several lines, which cannot be
/// cut out word by word: an armoured block (a PEM header, the key follows on
/// the next lines) or a base64 block wrapped over lines (MIME base64 is 76
/// columns): two or more consecutive lines made only of base64 characters, 80 or
/// more in all. A line of prose has spaces or punctuation, so it never joins
/// such a run.
bool looksLikeBlockSecret(String value) {
  if (_pemHeader.hasMatch(value)) return true;
  var lines = 0;
  var chars = 0;
  for (final line in value.split(_lineBreak)) {
    final t = line.trim();
    if (_blobLine.hasMatch(t)) {
      lines++;
      chars += t.length;
      if (lines >= 2 && chars >= 80) return true;
    } else {
      lines = 0;
      chars = 0;
    }
  }
  return false;
}
