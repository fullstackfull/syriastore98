import 'dart:convert';

import 'file_tree.dart';

/// Backup and editor suffixes that do not make a secret any less of one:
/// `key.properties.bak` is `key.properties`.
const List<String> _backupSuffixes = <String>[
  '.bak',
  '.old',
  '.orig',
  '.save',
  '.copy',
  '.tmp',
  '.swp',
  '~',
];

const List<String> _secretSuffixes = <String>[
  '.jks',
  '.keystore',
  '.p12',
  '.pfx',
  '.p8',
  '.pem',
  '.mobileprovision',
  '.cer',
  '.key',
  '.env',
];

const Set<String> _secretNames = <String>{
  'key.properties',
  'local.properties',
  '.env',
  '.envrc',
  'credentials.json',
};

/// A Firebase client file under ANY decorated name: `google-services.json`,
/// `google-services (1).json`, `GoogleService-Info-prod.plist`. It is
/// configuration, not a secret, but only the two the generator writes belong
/// in an export; any other copy is somebody else's project. Whether those two
/// are allowed is decided by who wrote them, not by the name.
final RegExp _firebaseClientFile =
    RegExp(r'^(?:google-services.*\.json|googleservice-info.*\.plist)$');

/// True when the file NAME alone marks [path] as key material, an environment
/// file, a credential or a Firebase client file. Case-insensitive, at any
/// depth, and blind to backup/editor suffixes. It is a name rule, not a proof
/// of safety: [filesWithPrivateKeyMaterial] looks at contents.
bool isSecretFileName(String path) {
  var name = path.split('/').last.toLowerCase();
  var stripped = true;
  while (stripped) {
    stripped = false;
    for (final suffix in _backupSuffixes) {
      if (name.length > suffix.length && name.endsWith(suffix)) {
        name = name.substring(0, name.length - suffix.length);
        stripped = true;
      }
    }
  }
  if (_secretNames.contains(name) ||
      _firebaseClientFile.hasMatch(name) ||
      name.endsWith('key.properties') ||
      name.startsWith('.env.') ||
      _secretSuffixes.any(name.endsWith)) {
    return true;
  }
  if (name.endsWith('.json')) {
    return name.startsWith('credentials') ||
        name.contains('-adminsdk-') ||
        name.startsWith('firebase-adminsdk') ||
        name.startsWith('play-api-key') ||
        RegExp(r'^service[-_]?account').hasMatch(name);
  }
  return false;
}

/// A private key block: the `-----BEGIN ... PRIVATE KEY-----` line (RSA, EC,
/// DSA, OPENSSH, ENCRYPTED, PGP ... `PRIVATE KEY BLOCK`), then optionally the
/// header lines that precede the body (RFC 1421 `Proc-Type:` / `DEK-Info:` of a
/// legacy encrypted key, PGP `Version:` / `Comment:` armour), then base64. The
/// separators also match the escaped `\r` / `\n` of a key inside a JSON string.
final RegExp _privateKeyBlock =
    RegExp(r'-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY(?: BLOCK)?-----'
        r'(?:\s|\\r|\\n)*'
        r'(?:[A-Za-z][A-Za-z0-9-]*:[ \t][^\r\n\\]*(?:\s|\\r|\\n)*)*'
        r'[A-Za-z0-9+/=]{40,}');

/// Files whose CONTENT is a private key block (see [_privateKeyBlock]; also
/// inside a JSON string with escaped newlines), whatever their name. UTF-8
/// text is decoded as such; a file with a UTF-16 byte order mark, or with NUL
/// bytes in its head (UTF-16 without a mark), is decoded as UTF-16 in the
/// order(s) it could be, not skipped. The template's own detection patterns,
/// which spell the header but carry no body, are not matches. Files over
/// 2 MiB used to be skipped outright.
///
/// **No file is skipped now.** A large file passed over silently is the one
/// outcome the two callers cannot tell apart from a clean file — the
/// generator's own gate and the export verifier, whose contract says flatly
/// that no file contains a PEM private key. The gap was not hypothetical:
/// `assets/` is exported whole and already holds a file over that limit, and a
/// merchant's own slot file may be four times it. Decoding every large binary
/// three ways is the cost the limit was avoiding, so a large file is first
/// searched **as bytes** for the words such a block must contain, in ASCII and
/// both UTF-16 orders, and decoded only when they are there.
List<String> filesWithPrivateKeyMaterial(FileTree tree) {
  final found = <String>[];
  for (final path in tree.paths) {
    final bytes = tree.bytes(path)!;
    if (bytes.length > _fullTextLimit && !_mayHoldKeyMaterial(bytes)) {
      continue;
    }
    if (_candidateTexts(bytes).any(_privateKeyBlock.hasMatch)) {
      found.add(path);
    }
  }
  return found;
}

/// Above this size, [_mayHoldKeyMaterial] decides whether to decode at all.
const int _fullTextLimit = 2 * 1024 * 1024;

/// The ASCII bytes of `PRIVATE KEY`, and the same text as UTF-16 in both byte
/// orders: the three ways the words of a PEM header can sit in a file.
final List<List<int>> _keyNeedles = <List<int>>[
  'PRIVATE KEY'.codeUnits,
  <int>[
    for (final u in 'PRIVATE KEY'.codeUnits) ...<int>[u, 0]
  ],
  <int>[
    for (final u in 'PRIVATE KEY'.codeUnits) ...<int>[0, u]
  ],
];

/// True when [bytes] hold the words of a private key header somewhere. A plain
/// byte scan: no decoding, no allocation, and a false positive costs only the
/// decode that would have happened anyway.
bool _mayHoldKeyMaterial(List<int> bytes) {
  for (final needle in _keyNeedles) {
    final last = bytes.length - needle.length;
    for (var i = 0; i <= last; i++) {
      if (bytes[i] != needle[0]) continue;
      var match = true;
      for (var j = 1; j < needle.length; j++) {
        if (bytes[i + j] != needle[j]) {
          match = false;
          break;
        }
      }
      if (match) return true;
    }
  }
  return false;
}

/// The ways [bytes] could be read as text: one for UTF-8 and for UTF-16 with a
/// byte order mark, both byte orders for NUL-interleaved text without one.
Iterable<String> _candidateTexts(List<int> bytes) sync* {
  if (bytes.length >= 2 && bytes[0] == 0xFF && bytes[1] == 0xFE) {
    yield _utf16(bytes, 2, littleEndian: true);
    return;
  }
  if (bytes.length >= 2 && bytes[0] == 0xFE && bytes[1] == 0xFF) {
    yield _utf16(bytes, 2, littleEndian: false);
    return;
  }
  final head = bytes.length < 8192 ? bytes : bytes.sublist(0, 8192);
  if (!head.contains(0)) {
    yield utf8.decode(bytes, allowMalformed: true);
    return;
  }
  yield _utf16(bytes, 0, littleEndian: true);
  yield _utf16(bytes, 0, littleEndian: false);
}

String _utf16(List<int> bytes, int start, {required bool littleEndian}) {
  final units = <int>[
    for (var i = start; i + 1 < bytes.length; i += 2)
      littleEndian
          ? bytes[i] | (bytes[i + 1] << 8)
          : (bytes[i] << 8) | bytes[i + 1],
  ];
  return String.fromCharCodes(units);
}
