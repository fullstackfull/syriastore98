import 'dart:convert';
import 'dart:typed_data';

import 'sha256.dart';

/// The longest value (in UTF-16 code units) an entry may stand for. No
/// identifier is anywhere near it; the bound keeps a corrupt `length` in a
/// denylist file from allocating gigabytes.
const int _maxEntryLength = 4096;

/// One hashed identifier of a former merchant (or of the template vendor) that
/// must not appear in the reusable core or in any generated merchant source
/// (owner directive D-023). Only the SHA-256 of the normalised value is stored;
/// the plain value is never written to the repository.
class DenylistEntry {
  const DenylistEntry({
    required this.id,
    required this.category,
    required this.scope,
    required this.hash,
    required this.length,
    required this.mask,
  });

  /// Builds an entry from the plain value (a tool does this once; the value is
  /// not kept). [scope] is `hard` (a finding fails the check) or `soft` (it is
  /// reported only).
  ///
  /// [foldArabic] selects the normalisation the hash follows (see
  /// [LegacyIdentityDenylist.normalize]); it must be the flag of the list the
  /// entry goes into.
  ///
  /// Throws an [ArgumentError] (whose message never carries the value) when
  /// the scanner could not find the value in a text that holds it: a value
  /// with punctuation the scanner splits on (`&`, an apostrophe, a comma), a
  /// leading or trailing mark (`@name`, `name.`), a line break, more than four
  /// words, or nothing at all.
  factory DenylistEntry.fromPlain(
      String id, String category, String scope, String plain,
      {bool foldArabic = true}) {
    final normalised =
        LegacyIdentityDenylist.normalize(plain, foldArabic: foldArabic);
    final trimmed = plain.trim();
    final head = trimmed.runes.take(4).toList();
    final entry = DenylistEntry(
      id: id,
      category: category,
      scope: scope,
      hash: sha256OfString(normalised),
      length: normalised.length,
      mask: '${String.fromCharCodes(head)}…',
    );
    // An entry the scanner can never find (punctuation it splits words on, a
    // leading or trailing mark it trims, more than four words, a line break,
    // nothing at all) would sit in the list and protect nothing. The message
    // never carries the value.
    if (!LegacyIdentityDenylist([entry], foldArabic: foldArabic)
        .scanText(plain)
        .any((hit) => hit.id == id)) {
      throw ArgumentError(
          'denylist entry "$id" cannot be matched by the scanner: write the '
          'value as it appears in text, without surrounding punctuation, '
          'quotes, "&", apostrophes or line breaks, in at most four words');
    }
    return entry;
  }

  factory DenylistEntry.fromJson(Object? json) {
    if (json is! Map) {
      throw const FormatException('denylist entry is not an object');
    }
    final id = json['id'];
    final category = json['category'];
    final scope = json['scope'];
    final hash = json['hash'];
    final length = json['length'];
    final mask = json['mask'];
    if (id is! String ||
        category is! String ||
        (scope != 'hard' && scope != 'soft') ||
        hash is! String ||
        !RegExp(r'^[0-9a-f]{64}$').hasMatch(hash) ||
        length is! int ||
        length < 1 ||
        length > _maxEntryLength) {
      throw const FormatException('denylist entry is malformed');
    }
    return DenylistEntry(
        id: id,
        category: category,
        scope: scope as String,
        hash: hash,
        length: length,
        mask: mask is String ? mask : '…');
  }

  final String id;
  final String category;
  final String scope;
  final String hash;

  /// Length of the normalised value in UTF-16 code units (a cheap pre-filter).
  final int length;

  /// First four characters and an ellipsis: enough for a person to recognise
  /// the item, never enough to reconstruct it.
  final String mask;

  bool get isHard => scope == 'hard';

  Map<String, Object?> toJson() => <String, Object?>{
        'id': id,
        'category': category,
        'scope': scope,
        'hash': hash,
        'length': length,
        'mask': mask,
      };
}

/// A place where a denylisted value was found. Carries no plaintext.
class LegacyIdentityHit {
  const LegacyIdentityHit({
    required this.id,
    required this.category,
    required this.scope,
    required this.line,
    required this.mask,
  });

  final String id;
  final String category;
  final String scope;
  final int line;
  final String mask;

  bool get isHard => scope == 'hard';

  @override
  String toString() => '$id ($category, $scope) at line $line';
}

/// A hashed list of identifiers that must never reach the template or a
/// merchant's generated source, and the scanner that looks for them.
///
/// ## Normalisation: two rules, declared by the file
///
/// A candidate is *normalised* and hashed with SHA-256; it is a finding when
/// the digest is an entry's. How an entry was normalised before it was hashed
/// cannot be recovered from the hash, so a denylist file declares it in its
/// `normalization` field and the list keeps that as [foldArabic]:
///
/// - [legacyNormalization] (`foldArabic == false`): trim, lower-case, collapse
///   white space. The real file was hashed this way and its plain values are
///   not available, so it keeps this rule; every hash in it matches exactly as
///   it did. Arabic text is not folded on either side.
/// - [foldedNormalization] (`foldArabic == true`, the default of a list built
///   in memory): invisible characters removed (the format characters and the
///   other default-ignorable code points, see below), Arabic folded
///   (diacritics, tatweel, alef forms), then the above.
///   `tool/build_legacy_denylist.dart` writes this form from a private list of
///   plain values; only the owner has them.
///
/// An unknown or missing marker is refused. The rest of the scanner (token
/// boundaries, joined forms, escapes, UTF-16) does not depend on the rule: it
/// changes what is cut out of the text, never what an entry hashes to.
///
/// ## What it finds
///
/// Candidates are cut out of each line of text:
///
/// - **words**: maximal runs of characters that are not white space, control
///   or format characters, quotes, brackets, `< > = , ; | \ ! * ^ ~` or, outside
///   ASCII, any punctuation, symbol or separator (curly quotes, guillemets,
///   dashes, ellipsis, trade marks, bullets, the Arabic comma / semicolon /
///   question mark ...); a trailing or leading `. , : ; - _ / ? & # % $ + @`
///   is trimmed. Format characters (zero-width, bidi, soft hyphen, BOM) also
///   separate words, and a line that holds any is scanned a second time with
///   them removed. The other default-ignorable code points (the combining
///   grapheme joiner, the variation selectors, the Hangul fillers, the Khmer
///   inherent vowels, the Mongolian free variation selectors) are word
///   characters in that first reading, as they always were; a line that holds
///   one is scanned again with them as separators and again with them removed;
/// - **parts of a word**: the word, its parts between `/ : @ ? & # % $ +`, the
///   runs of up to eight dot-separated labels (hosts and package names), the
///   runs of up to eight slash-separated segments (paths), and the pieces
///   between `. _ - / : @ ? & # % $ +` and between camelCase humps, every
///   run of one to four of them joined with one space and joined with
///   nothing (`zephyr_mart`, `zephyr.mart`, `ZephyrMart` are `zephyr mart` and
///   `zephyrmart`; `my-zephyrmart-app` holds `zephyrmart`), and joined with
///   the separator characters the text has between them, so that an entry
///   which carries `-`, `_`, `@`, `:`, `.` or `/` of its own is found inside
///   a longer token (an e-mail address in `mailto:` + address + `?subject=Hi`,
///   a hyphenated project id in `<id>-default-rtdb.firebaseio.com`,
///   `us-central1-<id>.cloudfunctions.net` or `<id>-prod`, the host
///   `api.zephyrmart.example` in `staging-api.zephyrmart.example`);
/// - **words side by side**: runs of two to four words, and of two to four
///   pieces across neighbouring words, joined with one space (`Old
///   Zephyr-Mart`);
/// - **escapes**: the line again with `\uXXXX`, `\u{...}`, `\UXXXX`,
///   `\UXXXXXXXX`, `&#N;` / `&#xN;` (with any number of leading zeros) and
///   `%XX` (UTF-8) resolved, up to three rounds, under the same line number; a
///   run of backslashes in front of the `u` / `U` counts as one (the escape
///   inside a string of JSON inside JSON, `\\u006f`). The line is decoded
///   twice, with the short forms only and with every form, and both readings
///   are scanned: an escape read as one more character can glue a neighbour to
///   a name that the other reading keeps apart;
/// - **bytes**: UTF-8, and UTF-16 (a byte order mark, or ASCII text with a
///   NUL beside every letter in the first kilobyte), little- or big-endian.
///
/// An identifier is therefore found as a value, a path segment, a host (or a
/// suffix of one), a package-name segment, part of a Firebase app id, a
/// brand in any of its joined spellings.
///
/// ## What it deliberately does not do, and cannot see
///
/// - It is not a substring search: a name inside a longer word without a
///   separator (`xoldshopx`, `oldshopper`, `myzephyrmart`) is not a finding,
///   and neither is a name at a letter / digit boundary (`oldshop2`,
///   `Zephyr2Mart` is `zephyr2` + `mart`). Words are never run together across
///   white space or punctuation (`old shop` is not `oldshop`).
/// - Runs are capped at four pieces or words and eight labels or segments
///   (also when the pieces keep their own separators); anything longer is
///   found only as a whole word, a part between `/ : @ ? & # % $ +` or a
///   dotted / slashed run, and an entry of more than four words can never be
///   found ([DenylistEntry.fromPlain] refuses one). An e-mail address or a
///   project id of five or more pieces is therefore found alone, not inside
///   a longer token such as `mailto:...`.
/// - Look-alikes are not folded: other scripts (a Cyrillic `o`), full-width
///   and mathematical letters, accents (`\u00F4`), Unicode hyphens and dashes
///   as `-`, NFKC. Arabic folding is exactly diacritics U+064B-U+065F and
///   U+0670, tatweel U+0640 and the alef forms; heh / ta marbuta, ya / alef
///   maksura and Quranic marks are not folded.
/// - Transformed text is not seen: reversed or ROT13 text, Base64 or hex
///   dumps of a name, a name built by concatenation in code (`"old" + "shop"`),
///   a name split over two lines, `\xNN` / octal / named-entity (`&amp;`)
///   escapes, punycode, more than three rounds of nested escapes.
/// - Containers are not opened: a compressed PNG chunk, a ZIP / APK / AAB,
///   PDF streams, a database page. UTF-32 and legacy code pages
///   (Windows-1256, ISO-8859-6, Shift-JIS) are not decoded, and UTF-16 text
///   that starts after the first kilobyte of a file without a byte order mark
///   is not decoded (UTF-16 Arabic needs the mark).
/// - Each line stands alone. A line number is that of the original text; for
///   UTF-16 it is the line of the decoded text.
/// - A finding says an entry matched, never what: reports carry the entry id,
///   category, scope, line and a mask of the first four characters. The one
///   exception is a file or directory NAME that matches: the tool reports the
///   file by its path, because the path is what matched and the file is in the
///   public tree.
class LegacyIdentityDenylist {
  LegacyIdentityDenylist(Iterable<DenylistEntry> entries,
      {this.foldArabic = true})
      : entries = List<DenylistEntry>.unmodifiable(entries) {
    for (final e in this.entries) {
      if (e.length < 1 || e.length > _maxEntryLength) {
        throw ArgumentError(
            'denylist entry "${e.id}" has a length outside 1..$_maxEntryLength');
      }
      (_byHash[e.hash] ??= <DenylistEntry>[]).add(e);
      _prefixes.add(int.parse(e.hash.substring(0, 8), radix: 16));
      _lengths.add(e.length);
      if (e.length > _maxLength) _maxLength = e.length;
    }
    _lengthFlags = List<bool>.filled(_maxLength + 1, false);
    for (final n in _lengths) {
      if (n >= 0) _lengthFlags[n] = true;
    }
  }

  /// [allowEmpty] accepts a list without a `hard` entry; it exists for tests.
  factory LegacyIdentityDenylist.fromJson(Object? json,
      {bool allowEmpty = false}) {
    if (json is! Map) throw const FormatException('denylist is not an object');
    if (json['schema'] != 1) {
      throw const FormatException('unsupported denylist schema');
    }
    if (json['algorithm'] != 'sha256') {
      throw const FormatException('unsupported denylist algorithm');
    }
    final marker = json['normalization'];
    final bool fold;
    if (marker == legacyNormalization) {
      fold = false;
    } else if (marker == foldedNormalization) {
      fold = true;
    } else {
      throw const FormatException('unsupported denylist normalization');
    }
    final raw = json['entries'];
    if (raw is! List) {
      throw const FormatException('denylist has no entries list');
    }
    final list = LegacyIdentityDenylist(raw.map(DenylistEntry.fromJson),
        foldArabic: fold);
    // A list with no hard entry enforces nothing and passes every scan: it is
    // almost certainly a mistake (a truncated or emptied file), so it is
    // refused. Only a test that wants an empty list asks for one.
    if (!allowEmpty && !list.entries.any((e) => e.isHard)) {
      throw const FormatException('denylist has no hard entry');
    }
    return list;
  }

  /// The `normalization` marker of a file hashed before Arabic folding
  /// existed (the real denylist): trim, lower-case, single spaces.
  static const String legacyNormalization =
      'trim, lower-case, single spaces; length in UTF-16 code units';

  /// The marker of a file whose values were normalised with format characters
  /// removed and Arabic folded (what [normalize] does by default).
  static const String foldedNormalization = 'remove format characters, fold '
      'Arabic (diacritics, tatweel, alef forms), trim, lower-case, single '
      'spaces; length in UTF-16 code units';

  final List<DenylistEntry> entries;

  /// True when the hashes follow [foldedNormalization], false for
  /// [legacyNormalization]. It is the file's own declaration and applies to
  /// the entries and to the text scanned against them alike; the token
  /// boundaries, joined forms and encodings do not depend on it.
  final bool foldArabic;
  final Map<String, List<DenylistEntry>> _byHash =
      <String, List<DenylistEntry>>{};
  final Set<int> _prefixes = <int>{};

  /// Candidates already hashed that matched nothing (bounded; only misses are
  /// remembered, so a match is never skipped).
  final Set<String> _misses = <String>{};
  static const int _maxRememberedMisses = 1 << 16;
  final Set<int> _lengths = <int>{};
  int _maxLength = 0;
  late final List<bool> _lengthFlags;

  /// Multi-word entries cannot be told apart from their hash, so shingles of
  /// up to this many words are always tried.
  static const int _maxWords = 4;

  /// The most dot-separated labels (and slash-separated segments) of one name
  /// that are joined into a candidate; a longer run is never tested. Together
  /// with the length of the longest entry this bounds the work per token.
  static const int _maxJoinedParts = 8;

  /// The most neighbouring pieces of one token that are joined with the
  /// separator characters the text has between them (`info@zephyrmart.example`
  /// inside `mailto:info@zephyrmart.example?subject=Hi`).
  static const int _maxSeparatedPieces = 4;

  static final RegExp _formatChars = RegExp(r'\p{Cf}', unicode: true);

  /// The Default_Ignorable_Code_Point characters that are not format
  /// characters: nothing is drawn for them, so a name that holds one reads as
  /// the plain name, but they are letters or combining marks to Unicode
  /// (category Lo / Mn / Cn). The combining grapheme joiner U+034F, the Hangul
  /// fillers U+115F U+1160 U+3164 U+FFA0, the Khmer inherent vowels U+17B4
  /// U+17B5, the Mongolian free variation selectors U+180B-U+180F, the
  /// variation selectors U+FE00-U+FE0F and U+E0100-U+E01EF, and the reserved
  /// code points Unicode defines as ignorable (U+2065, U+FFF0-U+FFF8,
  /// U+E0000-U+E0FFF). The list is explicit, so that what the scanner reads
  /// does not move with the SDK's Unicode tables; a test compares it with
  /// `\p{Default_Ignorable_Code_Point}`.
  static const String _otherIgnorableClass = r'\u034F\u115F\u1160\u17B4\u17B5'
      r'\u180B-\u180F\u2065\u3164\uFE00-\uFE0F\uFFA0\uFFF0-\uFFF8'
      r'\u{E0000}-\u{E0FFF}';
  static final RegExp _otherIgnorable =
      RegExp('[$_otherIgnorableClass]', unicode: true);
  static final RegExp _allIgnorable =
      RegExp('[\\p{Cf}$_otherIgnorableClass]', unicode: true);
  static final RegExp _whitespace = RegExp(r'\s+');

  /// Removes the invisible format characters (Unicode category Cf: zero-width
  /// space / joiner / non-joiner, bidi marks and embeddings, soft hyphen, word
  /// joiner, byte order mark, Arabic letter mark, tag characters).
  static String _stripFormatChars(String s) => s.replaceAll(_formatChars, '');

  /// Removes every invisible character: the format characters and the other
  /// default-ignorable code points ([_otherIgnorableClass]).
  static String _stripIgnorable(String s) => s.replaceAll(_allIgnorable, '');

  /// The one Arabic folding the scanner applies, to entries and to text alike:
  /// the diacritics U+064B-U+065F and U+0670 and the tatweel U+0640 are
  /// removed, and the alef forms U+0623 U+0625 U+0622 U+0671 become U+0627.
  /// Nothing else is folded (not heh / ta marbuta, not ya / alef maksura).
  static String _foldArabic(String s) {
    var needed = false;
    for (final u in s.codeUnits) {
      if (u >= 0x0622 && u <= 0x0671) {
        needed = true;
        break;
      }
    }
    if (!needed) return s;
    final out = StringBuffer();
    for (final u in s.codeUnits) {
      if ((u >= 0x064B && u <= 0x065F) || u == 0x0670 || u == 0x0640) continue;
      if (u == 0x0623 || u == 0x0625 || u == 0x0622 || u == 0x0671) {
        out.writeCharCode(0x0627);
      } else {
        out.writeCharCode(u);
      }
    }
    return out.toString();
  }

  /// The value as it is hashed. With [foldArabic] (the default; the
  /// [foldedNormalization] rule): format characters removed, Arabic folded,
  /// trimmed, lower-cased, runs of white space collapsed to one space. Without
  /// it (the [legacyNormalization] rule of the real file): exactly trim,
  /// lower-case, collapse; nothing else, so the hash of any string is what it
  /// always was. For Latin text the two are identical.
  static String normalize(String value, {bool foldArabic = true}) {
    if (!foldArabic) {
      return value.trim().toLowerCase().replaceAll(_whitespace, ' ');
    }
    return _foldArabic(_stripIgnorable(value))
        .trim()
        .toLowerCase()
        .replaceAll(_whitespace, ' ');
  }

  Map<String, Object?> toJson() => <String, Object?>{
        'schema': 1,
        'algorithm': 'sha256',
        'normalization': foldArabic ? foldedNormalization : legacyNormalization,
        'entries': <Object?>[for (final e in entries) e.toJson()],
      };

  /// True when the whole [value] (normalised) is a `hard` denylisted value:
  /// a Firebase project id, a package name, a host, a client id ...
  bool matchesValue(String value) {
    final n = normalize(value, foldArabic: foldArabic);
    if (n.isEmpty || !_lengths.contains(n.length)) return false;
    return (_byHash[sha256OfString(n)] ?? const <DenylistEntry>[])
        .any((e) => e.isHard);
  }

  // ---- character classes ----------------------------------------------
  //
  // Word separators. In ASCII: white space, control characters, quotes,
  // brackets and `< > = , ; ( ) { } | \ ` ! * ^ ~`. Outside ASCII every
  // punctuation, symbol, separator, format and control character (Unicode
  // categories P S Z Cf Cc): curly quotes, guillemets, dashes, ellipsis, trade
  // marks, bullets, no-break spaces, the Arabic comma / semicolon / question
  // mark, the replacement character ... Format characters (zero width, bidi,
  // soft hyphen, BOM) separate words too, and the line is scanned a second time
  // with them removed. The characters that can sit inside an identifier
  // (. - _ / : @ ? & # % $ +) are ASCII and are split further below.
  static const int _wordChar = 1;
  static const int _separatorChar = 2;
  static const int _formatChar = 3;

  // A default-ignorable character that is not a format character
  // ([_otherIgnorable]). It is a word character in the first reading of a line
  // (exactly what it always was), and separates words like a format character
  // in the second reading ([_tokenize] with `ignorableSeparates`).
  static const int _ignorableChar = 4;

  static final Uint8List _asciiClass = _buildAsciiClass();

  static Uint8List _buildAsciiClass() {
    final t = Uint8List(128)..fillRange(0, 128, _wordChar);
    for (var i = 0; i <= 0x20; i++) {
      t[i] = _separatorChar; // controls, \t \n \v \f \r, space
    }
    t[0x7f] = _separatorChar;
    for (final c in '"\'<>=,;(){}[]|\\`!*^~'.codeUnits) {
      t[c] = _separatorChar;
    }
    return t;
  }

  static Uint8List _tableOf(String chars) {
    final t = Uint8List(128);
    for (final c in chars.codeUnits) {
      t[c] = 1;
    }
    return t;
  }

  // Splits a word into the parts of a path (/ : @ ? & # % $ +).
  static final Uint8List _pathTable = _tableOf('/:@?&#%\$+');
  // Everything that joins the parts of an identifier.
  static final Uint8List _segmentTable = _tableOf('._-/:@?&#%\$+');
  static final Uint8List _dotTable = _tableOf('.');
  static final Uint8List _slashTable = _tableOf('/');
  // Punctuation trimmed from the ends of a word or a part.
  static final Uint8List _trimTable = _tableOf('.,:;-_/?&#%\$+@');

  static final RegExp _separatorPattern =
      RegExp(r'[\p{P}\p{S}\p{Z}\p{Cc}]', unicode: true);
  static final Uint8List _bmpClass = Uint8List(0x10000);
  static final Map<int, int> _astralClass = <int, int>{};

  static int _classOfBmp(int u) {
    final known = _bmpClass[u];
    if (known != 0) return known;
    final String c = String.fromCharCode(u);
    final cls = (u >= 0xd800 && u <= 0xdfff)
        ? _separatorChar
        : _formatChars.hasMatch(c)
            ? _formatChar
            : _otherIgnorable.hasMatch(c)
                ? _ignorableChar
                : _separatorPattern.hasMatch(c)
                    ? _separatorChar
                    : _wordChar;
    _bmpClass[u] = cls;
    return cls;
  }

  static int _classOfAstral(int cp) {
    return _astralClass[cp] ??= () {
      final c = String.fromCharCode(cp);
      return _formatChars.hasMatch(c)
          ? _formatChar
          : _otherIgnorable.hasMatch(c)
              ? _ignorableChar
              : _separatorPattern.hasMatch(c)
                  ? _separatorChar
                  : _wordChar;
    }();
  }

  /// The words of [s] (maximal runs of word characters, in the original case),
  /// whether a format character was seen and whether another default-ignorable
  /// character was (it is part of a word, or with [ignorableSeparates] a
  /// separator like a format character).
  static (List<String>, bool, bool) _tokenize(String s,
      {bool ignorableSeparates = false}) {
    final words = <String>[];
    var format = false;
    var ignorable = false;
    var start = -1;
    final n = s.length;
    for (var i = 0; i < n; i++) {
      final u = s.codeUnitAt(i);
      int cls;
      var width = 1;
      if (u < 0x80) {
        cls = _asciiClass[u];
      } else if (u >= 0xd800 && u <= 0xdbff && i + 1 < n) {
        final low = s.codeUnitAt(i + 1);
        if (low >= 0xdc00 && low <= 0xdfff) {
          cls = _classOfAstral(0x10000 + ((u - 0xd800) << 10) + (low - 0xdc00));
          width = 2;
        } else {
          cls = _separatorChar;
        }
      } else {
        cls = _classOfBmp(u);
      }
      if (cls == _ignorableChar) {
        ignorable = true;
        if (!ignorableSeparates) cls = _wordChar;
      }
      if (cls == _wordChar) {
        if (start < 0) start = i;
      } else {
        if (cls == _formatChar) format = true;
        if (start >= 0) {
          words.add(s.substring(start, i));
          start = -1;
        }
      }
      i += width - 1;
    }
    if (start >= 0) words.add(s.substring(start));
    return (words, format, ignorable);
  }

  /// The non-empty parts of [s] between characters of [table].
  static List<String> _split(String s, Uint8List table) {
    final parts = <String>[];
    var start = 0;
    final n = s.length;
    for (var i = 0; i < n; i++) {
      final u = s.codeUnitAt(i);
      if (u < 0x80 && table[u] != 0) {
        if (i > start) parts.add(s.substring(start, i));
        start = i + 1;
      }
    }
    if (n > start) parts.add(s.substring(start));
    return parts;
  }

  /// Like [_split], and the separator text the string has between each two
  /// neighbouring parts: `gaps[i]` lies between `parts[i]` and `parts[i + 1]`
  /// (so there is one gap fewer than parts).
  static (List<String>, List<String>) _splitWithGaps(
      String s, Uint8List table) {
    final parts = <String>[];
    final gaps = <String>[];
    final n = s.length;
    bool isSeparator(int i) {
      final u = s.codeUnitAt(i);
      return u < 0x80 && table[u] != 0;
    }

    var i = 0;
    while (i < n) {
      final gapStart = i;
      while (i < n && isSeparator(i)) {
        i++;
      }
      if (i >= n) break;
      if (parts.isNotEmpty) gaps.add(s.substring(gapStart, i));
      final partStart = i;
      while (i < n && !isSeparator(i)) {
        i++;
      }
      parts.add(s.substring(partStart, i));
    }
    return (parts, gaps);
  }

  static String _trim(String s) {
    var start = 0;
    var end = s.length;
    while (start < end) {
      final u = s.codeUnitAt(start);
      if (u < 0x80 && _trimTable[u] != 0) {
        start++;
      } else {
        break;
      }
    }
    while (end > start) {
      final u = s.codeUnitAt(end - 1);
      if (u < 0x80 && _trimTable[u] != 0) {
        end--;
      } else {
        break;
      }
    }
    return s.substring(start, end);
  }

  // ---- camelCase ---------------------------------------------------------

  static final Uint8List _caseClass =
      Uint8List(0x10000); // 0 unknown, 1 upper, 2 lower, 3 neither

  static int _caseOf(int u) {
    if (u < 0x80) {
      if (u >= 0x41 && u <= 0x5a) return 1;
      if (u >= 0x61 && u <= 0x7a) return 2;
      return 3;
    }
    if (u > 0xffff) return 3;
    final known = _caseClass[u];
    if (known != 0) return known;
    final c = String.fromCharCode(u);
    final cls = c.toLowerCase() != c
        ? 1
        : c.toUpperCase() != c
            ? 2
            : 3;
    _caseClass[u] = cls;
    return cls;
  }

  static bool _isDigit(int u) => u >= 0x30 && u <= 0x39;

  /// True when an upper-case letter starts a new hump of a camelCase name at
  /// [i]: `zephyrMart` (lower then Upper), `Zephyr2Mart` (digit then Upper),
  /// `XMLMart` (the last capital of a run that is followed by a lower-case).
  static bool _isHump(String s, int i) {
    if (i == 0 || _caseOf(s.codeUnitAt(i)) != 1) return false;
    final prev = s.codeUnitAt(i - 1);
    final prevCase = _caseOf(prev);
    if (prevCase == 2 || _isDigit(prev)) return true;
    return prevCase == 1 &&
        i + 1 < s.length &&
        _caseOf(s.codeUnitAt(i + 1)) == 2;
  }

  /// True when [raw] has identifier punctuation or a camelCase hump inside.
  static bool _hasStructure(String raw) {
    final n = raw.length;
    for (var i = 0; i < n; i++) {
      final u = raw.codeUnitAt(i);
      if (u < 0x80 && _segmentTable[u] != 0) return true;
      if (_isHump(raw, i)) return true;
    }
    return false;
  }

  /// The camelCase pieces of one segment, lower-cased; a single piece when the
  /// segment has no hump.
  static List<String> _humps(String segment) {
    final pieces = <String>[];
    var start = 0;
    for (var i = 1; i < segment.length; i++) {
      if (_isHump(segment, i)) {
        pieces.add(segment.substring(start, i).toLowerCase());
        start = i;
      }
    }
    pieces.add(segment.substring(start).toLowerCase());
    return pieces;
  }

  bool _hasLength(int n) => n < _lengthFlags.length && _lengthFlags[n];

  /// Scans text, reporting each denylisted value once per line.
  List<LegacyIdentityHit> scanText(String text) {
    if (entries.isEmpty || text.isEmpty) return const <LegacyIdentityHit>[];
    final hits = <LegacyIdentityHit>[];
    final lines = text.split('\n');
    for (var i = 0; i < lines.length; i++) {
      if (lines[i].trim().isEmpty) continue;
      final seen = <String>{};
      _scanLine(lines[i], i + 1, seen, hits);
      // A name written as escapes is looked for in the decoded line too, under
      // the line number of the original line. The line is decoded twice: with
      // the short forms only (`\uXXXX`, six-digit references: what it always
      // was) and with every form. An escape read as one more character can glue
      // a neighbour to a name that the reading without it keeps apart, so both
      // readings are scanned and nothing found before is lost.
      final basic = _decodeEscapesBasic(lines[i]);
      if (basic != lines[i]) _scanLine(basic, i + 1, seen, hits);
      final wide = _decodeEscapes(lines[i]);
      if (wide != lines[i] && wide != basic) _scanLine(wide, i + 1, seen, hits);
    }
    return hits;
  }

  // `\u{...}` (any number of digits, leading zeros included), `\uXXXX`, and
  // `\UXXXX` / `\UXXXXXXXX` (property lists, C99, Objective-C).
  static final RegExp _jsonEscape =
      RegExp(r'\\u\{([0-9a-fA-F]+)\}|\\u([0-9a-fA-F]{4})|'
          r'\\U([0-9a-fA-F]{4})([0-9a-fA-F]{4})?');
  static final RegExp _numericEntity =
      RegExp(r'&#(?:[xX]([0-9a-fA-F]+)|([0-9]+));?');
  static final RegExp _percentRun = RegExp(r'(?:%[0-9a-fA-F]{2})+');

  // A run of backslashes before `u` / `U` is an escaped backslash (the escape
  // written inside a string that is itself escaped, JSON in JSON): it stands
  // for the single backslash of the escape. The lookbehind starts a match at
  // the beginning of a run only, so a long run of backslashes costs one pass.
  static final RegExp _escapedBackslashes = RegExp(r'(?<!\\)\\{2,}(?=[uU])');

  static final RegExp _jsonEscapeBasic =
      RegExp(r'\\u(?:\{([0-9a-fA-F]{1,6})\}|([0-9a-fA-F]{4}))');
  static final RegExp _numericEntityBasic =
      RegExp(r'&#(?:[xX]([0-9a-fA-F]{1,6})|([0-9]{1,7}));?');

  static String _codePointBasic(String hex, int radix, String original) {
    final cp = int.parse(hex, radix: radix);
    if (cp == 0 || cp > 0x10ffff) return original;
    return String.fromCharCode(cp);
  }

  /// [_decodeEscapes] limited to the forms the scanner has always resolved:
  /// `\uXXXX`, `\u{...}` of up to six digits, `&#N;` of up to seven and `&#xN;`
  /// of up to six digits. Kept as a reading of its own (see [scanText]).
  static String _decodeEscapesBasic(String text) {
    var current = text;
    for (var round = 0; round < 3; round++) {
      var next = current;
      if (next.contains('%')) {
        next = next.replaceAllMapped(_percentRun, (m) {
          final run = m[0]!;
          final bytes = <int>[
            for (var i = 0; i < run.length; i += 3)
              int.parse(run.substring(i + 1, i + 3), radix: 16)
          ];
          return utf8.decode(bytes, allowMalformed: true);
        });
      }
      if (next.contains('&#')) {
        next = next.replaceAllMapped(_numericEntityBasic, (m) {
          final hex = m[1];
          final cp = hex != null ? int.parse(hex, radix: 16) : int.parse(m[2]!);
          if (cp == 0 || cp > 0x10ffff || (cp >= 0xd800 && cp <= 0xdfff)) {
            return m[0]!;
          }
          return String.fromCharCode(cp);
        });
      }
      if (next.contains(r'\u')) {
        next = next.replaceAllMapped(_jsonEscapeBasic, (m) {
          final braced = m[1];
          if (braced != null) {
            final cp = int.parse(braced, radix: 16);
            if (cp >= 0xd800 && cp <= 0xdfff) return m[0]!;
            return _codePointBasic(braced, 16, m[0]!);
          }
          // \uXXXX: a surrogate half is kept, its pair completes it
          final cp = int.parse(m[2]!, radix: 16);
          if (cp == 0) return m[0]!;
          return String.fromCharCode(cp);
        });
      }
      if (next == current) break;
      current = next;
    }
    return current;
  }

  /// The Unicode scalar value written with [digits] (any number of digits,
  /// leading zeros included), or null when it is zero or past U+10FFFF. A value
  /// with more significant digits than U+10FFFF has is never parsed (no
  /// overflow).
  static int? _scalarOf(String digits, int radix) {
    var from = 0;
    while (from < digits.length && digits.codeUnitAt(from) == 0x30) {
      from++;
    }
    final significant = digits.length - from;
    if (significant == 0 || significant > (radix == 16 ? 6 : 7)) return null;
    final cp = int.parse(digits.substring(from), radix: radix);
    return cp > 0x10ffff ? null : cp;
  }

  static bool _isSurrogate(int cp) => cp >= 0xd800 && cp <= 0xdfff;

  /// The text with its escapes resolved, for the encodings in which a name is
  /// commonly hidden in configuration and markup: JSON / JavaScript `\uXXXX`
  /// and `\u{...}`, property-list / C `\UXXXX` and `\UXXXXXXXX`, XML / HTML
  /// numeric entities (`&#N;`, `&#xN;`, any number of leading zeros) and
  /// percent escapes (`%XX`, UTF-8). They are resolved together and repeatedly
  /// (at most three rounds), so a mixture such as `\u006fl%64&#115;hop` and a
  /// nested one such as `%5Cu006f` are resolved too; an escaped backslash in
  /// front of the `u` (`\\u006f`, the form inside a string of JSON inside
  /// JSON) is resolved first. Returns [text] itself when there is nothing to
  /// resolve; an invalid escape is left as it is.
  static String _decodeEscapes(String text) {
    var current = text;
    for (var round = 0; round < 3; round++) {
      var next = current;
      if (next.contains('%')) {
        next = next.replaceAllMapped(_percentRun, (m) {
          final run = m[0]!;
          final bytes = <int>[
            for (var i = 0; i < run.length; i += 3)
              int.parse(run.substring(i + 1, i + 3), radix: 16)
          ];
          return utf8.decode(bytes, allowMalformed: true);
        });
      }
      if (next.contains('&#')) {
        next = next.replaceAllMapped(_numericEntity, (m) {
          final hex = m[1];
          final cp = hex != null ? _scalarOf(hex, 16) : _scalarOf(m[2]!, 10);
          if (cp == null || _isSurrogate(cp)) return m[0]!;
          return String.fromCharCode(cp);
        });
      }
      if (next.contains(r'\u') || next.contains(r'\U')) {
        next = next.replaceAllMapped(_escapedBackslashes, (_) => r'\');
        next = next.replaceAllMapped(_jsonEscape, (m) {
          final braced = m[1];
          if (braced != null) {
            final cp = _scalarOf(braced, 16);
            if (cp == null || _isSurrogate(cp)) return m[0]!;
            return String.fromCharCode(cp);
          }
          final four = m[2];
          if (four != null) {
            // \uXXXX: a surrogate half is kept, its pair completes it
            final cp = int.parse(four, radix: 16);
            if (cp == 0) return m[0]!;
            return String.fromCharCode(cp);
          }
          // \UXXXXXXXX when the eight digits are a code point (a surrogate
          // half is kept, as with \uXXXX); else \UXXXX (a UTF-16 unit) and the
          // four digits after it are text.
          final head = m[3]!;
          final tail = m[4];
          if (tail != null) {
            final cp = _scalarOf('$head$tail', 16);
            if (cp != null) return String.fromCharCode(cp);
          }
          final unit = int.parse(head, radix: 16);
          if (unit == 0) return m[0]!;
          return '${String.fromCharCode(unit)}${tail ?? ''}';
        });
      }
      if (next == current) break;
      current = next;
    }
    return current;
  }

  void _scanLine(
      String raw, int lineNo, Set<String> seen, List<LegacyIdentityHit> hits) {
    final prefixes = _prefixes;
    final misses = _misses;
    void test(String candidate) {
      if (candidate.isEmpty || !_hasLength(candidate.length)) return;
      // Source code repeats itself: a candidate that was hashed before and did
      // not match is not hashed again.
      if (misses.contains(candidate)) return;
      if (!prefixes.contains(sha256Prefix32(candidate))) {
        if (misses.length >= _maxRememberedMisses) misses.clear();
        misses.add(candidate);
        return;
      }
      final matches = _byHash[sha256OfString(candidate)];
      if (matches == null) return;
      for (final e in matches) {
        if (seen.add(e.id)) {
          hits.add(LegacyIdentityHit(
              id: e.id,
              category: e.category,
              scope: e.scope,
              line: lineNo,
              mask: e.mask));
        }
      }
    }

    final folded = foldArabic ? _foldArabic(raw) : raw;
    // Format characters separate words (a trailing zero-width mark or a bidi
    // control next to a name) ...
    final (sawFormat, sawIgnorable) = _scanTokens(folded, test);
    // ... and, removed, they also join the pieces of a name they were hidden in.
    if (sawFormat) _scanTokens(_stripFormatChars(folded), test);
    // The other invisible characters (a combining grapheme joiner, a variation
    // selector, a Hangul filler ...) were word characters in the readings
    // above, which are exactly what they always were; they are now read like
    // format characters: separating words, and removed.
    if (sawIgnorable) {
      _scanTokens(folded, test, ignorableSeparates: true);
      _scanTokens(_stripIgnorable(folded), test);
    }
  }

  /// `a`, `b`, `c` -> "a b c" (or "abc"), for a run of at most four pieces.
  static String _join(List<String> p, int from, int to, String sep) {
    switch (to - from) {
      case 1:
        return '${p[from]}$sep${p[from + 1]}';
      case 2:
        return '${p[from]}$sep${p[from + 1]}$sep${p[from + 2]}';
      case 3:
        return '${p[from]}$sep${p[from + 1]}$sep${p[from + 2]}$sep${p[from + 3]}';
      default:
        return p.sublist(from, to + 1).join(sep);
    }
  }

  /// Tests every contiguous run of up to [maxParts] [parts] joined with
  /// [separator] (a single part too when [singles]). A run longer than the
  /// longest entry is never built, so the work is linear in the number of
  /// parts however many there are.
  void _scanJoined(List<String> parts, String separator, int maxParts,
      void Function(String) test,
      {required bool singles}) {
    final n = parts.length;
    final sepLength = separator.length;
    for (var a = 0; a < n; a++) {
      var sum = parts[a].length;
      if (sum > _maxLength) continue;
      if (singles) test(parts[a]);
      for (var b = a + 1; b < n && b - a < maxParts; b++) {
        sum += sepLength + parts[b].length;
        if (sum > _maxLength) break;
        if (_hasLength(sum)) test(_join(parts, a, b, separator));
      }
    }
  }

  /// Tests every piece of one token and every contiguous run of up to
  /// [_maxWords] pieces, joined with one space and joined with nothing.
  void _scanRuns(List<String> pieces, void Function(String) test) {
    final n = pieces.length;
    for (var a = 0; a < n; a++) {
      var sum = pieces[a].length;
      if (sum > _maxLength) continue;
      test(pieces[a]);
      for (var b = a + 1; b < n && b - a < _maxWords; b++) {
        final len = pieces[b].length;
        sum += len;
        if (sum > _maxLength) break;
        if (_hasLength(sum)) test(_join(pieces, a, b, ''));
        if (_hasLength(sum + (b - a))) test(_join(pieces, a, b, ' '));
      }
    }
  }

  /// Tests every run of two to [_maxSeparatedPieces] neighbouring [pieces]
  /// joined with the separators the text has between them ([gaps], one fewer
  /// than the pieces): the run is a piece-aligned substring of the token, so an
  /// entry that carries `-`, `_`, `@`, `:` (or `.` and `/`) of its own is found
  /// inside a longer token. A run longer than the longest entry is never built.
  void _scanSeparated(
      List<String> pieces, List<String> gaps, void Function(String) test) {
    final n = pieces.length;
    for (var a = 0; a + 1 < n; a++) {
      var sum = pieces[a].length;
      if (sum > _maxLength) continue;
      for (var b = a + 1; b < n && b - a < _maxSeparatedPieces; b++) {
        sum += gaps[b - 1].length + pieces[b].length;
        if (sum > _maxLength) break;
        if (!_hasLength(sum)) continue;
        final run = StringBuffer(pieces[a]);
        for (var k = a + 1; k <= b; k++) {
          run
            ..write(gaps[k - 1])
            ..write(pieces[k]);
        }
        test(run.toString());
      }
    }
  }

  /// Scans the words of one (folded) line; whether it holds format characters
  /// and whether it holds other default-ignorable characters.
  (bool, bool) _scanTokens(String line, void Function(String) test,
      {bool ignorableSeparates = false}) {
    final (rawWords, sawFormat, sawIgnorable) =
        _tokenize(line, ignorableSeparates: ignorableSeparates);
    final words = <String>[];
    // For each word: its pieces when it has structure, else null.
    final pieceLists = <List<String>?>[];
    var anyStructured = false;
    for (final rawWord in rawWords) {
      final trimmed = _trim(rawWord);
      if (trimmed.isEmpty) continue;
      final word = trimmed.toLowerCase();
      words.add(word);
      test(word);
      if (!_hasStructure(trimmed)) {
        pieceLists.add(null);
        continue;
      }
      anyStructured = true;
      for (final part in _split(word, _pathTable)) {
        final t = _trim(part);
        if (t.isEmpty) continue;
        test(t);
        final labels = _split(t, _dotTable);
        if (labels.length > 1) {
          _scanJoined(labels, '.', _maxJoinedParts, test, singles: true);
        }
      }
      // A path: com/zephyr/mart inside src/main/kotlin/com/zephyr/mart/Main.kt.
      final folders = _split(word, _slashTable);
      if (folders.length > 1) {
        _scanJoined(folders, '/', _maxJoinedParts, test, singles: false);
      }
      // The pieces between identifier punctuation, and, inside each piece, the
      // camelCase humps: ZephyrMart is zephyr + mart.
      final (segments, segmentGaps) = _splitWithGaps(trimmed, _segmentTable);
      final lower = <String>[for (final p in segments) p.toLowerCase()];
      _scanRuns(lower, test);
      _scanSeparated(lower, segmentGaps, test);
      var pieces = lower;
      if (segments.any(_hasStructure)) {
        final pieceGaps = <String>[];
        pieces = <String>[];
        for (var k = 0; k < segments.length; k++) {
          final humps = _humps(segments[k]);
          for (var h = 0; h < humps.length; h++) {
            // no separator between the humps of one segment
            if (pieces.isNotEmpty) {
              pieceGaps.add(h == 0 ? segmentGaps[k - 1] : '');
            }
            pieces.add(humps[h]);
          }
        }
        _scanRuns(pieces, test);
        _scanSeparated(pieces, pieceGaps, test);
      }
      pieceLists.add(pieces);
    }
    final count = words.length;
    for (var size = 2; size <= _maxWords; size++) {
      for (var a = 0; a + size <= count; a++) {
        var length = size - 1;
        for (var k = a; k < a + size; k++) {
          length += words[k].length;
        }
        if (_hasLength(length)) test(_join(words, a, a + size - 1, ' '));
      }
    }
    if (!anyStructured) return (sawFormat, sawIgnorable);
    // Runs of pieces across neighbouring words (Old Zephyr-Mart): only those
    // that touch a structured word, the rest are the word runs above.
    final flat = <String>[];
    final flatToken = <int>[];
    for (var i = 0; i < count; i++) {
      final pieces = pieceLists[i];
      if (pieces == null) {
        flat.add(words[i]);
        flatToken.add(i);
      } else {
        for (final p in pieces) {
          flat.add(p);
          flatToken.add(i);
        }
      }
    }
    for (var size = 2; size <= _maxWords; size++) {
      for (var a = 0; a + size <= flat.length; a++) {
        final first = flatToken[a];
        final last = flatToken[a + size - 1];
        if (first == last) continue;
        var touches = false;
        for (var t = first; t <= last; t++) {
          if (pieceLists[t] != null) {
            touches = true;
            break;
          }
        }
        if (!touches) continue;
        var length = size - 1;
        for (var k = a; k < a + size; k++) {
          length += flat[k].length;
        }
        if (_hasLength(length)) test(_join(flat, a, a + size - 1, ' '));
      }
    }
    return (sawFormat, sawIgnorable);
  }

  /// Scans a file's bytes: text decodes as UTF-8; in a binary (PNG, JPEG,
  /// font, audio) the readable runs between control bytes are scanned, which
  /// finds embedded metadata such as XMP, EXIF and tags. A UTF-16 file (a byte
  /// order mark, or ASCII text with a NUL between the letters in the first
  /// kilobyte) is decoded as UTF-16 little- or big-endian and scanned as well.
  List<LegacyIdentityHit> scanBytes(List<int> bytes) {
    if (bytes.isEmpty) return const <LegacyIdentityHit>[];
    final hits = scanText(utf8.decode(bytes, allowMalformed: true));
    final layout = _utf16Layout(bytes);
    if (layout == null) return hits;
    return <LegacyIdentityHit>[
      ...hits,
      ...scanText(_decodeUtf16(bytes, layout)),
    ];
  }

  /// Where UTF-16 text starts and in which byte order, or null.
  static ({int offset, bool bigEndian})? _utf16Layout(List<int> bytes) {
    final n = bytes.length;
    if (n >= 2) {
      if (bytes[0] == 0xff && bytes[1] == 0xfe) {
        return (offset: 2, bigEndian: false);
      }
      if (bytes[0] == 0xfe && bytes[1] == 0xff) {
        return (offset: 2, bigEndian: true);
      }
    }
    // No mark: ASCII text in UTF-16 has a NUL in every other byte, and the
    // byte beside the NUL is a printable character. Audio, images and other
    // binaries with many zero bytes do not have that second property.
    final pairs = (n < 1024 ? n : 1024) ~/ 2;
    if (pairs < 2) return null;
    var evenZero = 0, oddZero = 0; // NUL first / NUL second in the pair
    var letterFirst = 0, letterSecond = 0; // printable ASCII beside that NUL
    for (var i = 0; i < pairs; i++) {
      final first = bytes[2 * i] & 0xff;
      final second = bytes[2 * i + 1] & 0xff;
      if (first == 0) {
        evenZero++;
        if (_isTextByte(second)) letterSecond++;
      }
      if (second == 0) {
        oddZero++;
        if (_isTextByte(first)) letterFirst++;
      }
    }
    final most = pairs * 3 ~/ 10 + 1;
    final few = pairs ~/ 10;
    if (oddZero >= most && evenZero <= few && letterFirst * 10 >= oddZero * 9) {
      return (offset: 0, bigEndian: false);
    }
    if (evenZero >= most &&
        oddZero <= few &&
        letterSecond * 10 >= evenZero * 9) {
      return (offset: 0, bigEndian: true);
    }
    return null;
  }

  static bool _isTextByte(int b) =>
      (b >= 0x20 && b < 0x7f) || b == 0x09 || b == 0x0a || b == 0x0d;

  static String _decodeUtf16(
      List<int> bytes, ({int offset, bool bigEndian}) layout) {
    final count = (bytes.length - layout.offset) ~/ 2;
    final units = Uint16List(count);
    for (var i = 0; i < count; i++) {
      final a = bytes[layout.offset + 2 * i] & 0xff;
      final b = bytes[layout.offset + 2 * i + 1] & 0xff;
      units[i] = layout.bigEndian ? (a << 8) | b : (b << 8) | a;
    }
    return String.fromCharCodes(units);
  }
}
