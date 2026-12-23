// Builds the hashed former-merchant denylist (D-023) from a PRIVATE list of
// plain values. Only the owner holds those values; this tool is how they
// become the committed file tool/merchant_generator/legacy_identity_denylist.json
// without a plain value ever being written to the repository.
//
//   dart run tool/build_legacy_denylist.dart <values.json> [--out <file>]
//
// <values.json> is a JSON list, kept OUTSIDE the repository and deleted after
// use (never committed, never pasted into an issue, a log or a chat):
//
//   [
//     {"id": "host_01",  "category": "api_host",   "scope": "hard", "value": "..."},
//     {"id": "brand_01", "category": "brand_name", "scope": "hard", "value": "..."},
//     {"id": "vendor_01", "category": "template_vendor", "scope": "soft", "value": "..."}
//   ]
//
//   id        [a-z0-9_]+, unique, OPAQUE: it appears in CI output and in the
//             public file, so it must not give the value away (brand_03, not
//             brand_<the name>)
//   category  [a-z0-9_]+, a coarse area (api_host, brand_name, ...), opaque too
//   scope     "hard" (a finding fails the check) or "soft" (reported only)
//   value     the identifier as it appears in text: without surrounding
//             punctuation or quotes, no "&", apostrophe, comma or line break,
//             at most four words, at least five characters (a mask shows the
//             first four)
//
// The result is the folded form of the file (schema 1, "normalization" =
// LegacyIdentityDenylist.foldedNormalization): format characters removed,
// Arabic folded (diacritics, tatweel, alef forms), trimmed, lower-cased, single
// spaces, then SHA-256. It goes to standard output, or to --out <file>. Nothing
// is written unless the whole list is valid, and the result is checked before
// it is written: every value must be findable by the scanner, no value may
// occur twice, and the file must not contain any of its own values (the
// committed file is itself scanned by tool/scan_legacy_identity.dart).
//
// Nothing here prints a value: errors name the entry (its id, else its
// position), a summary gives counts only.
//
// Exit codes: 0 written · 2 usage error, unreadable or invalid input,
// unwritable output.
import 'dart:convert';
import 'dart:io';

import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

void main(List<String> args) =>
    exit(runBuildLegacyDenylist(args, out: stdout, err: stderr));

const String _usage =
    'usage: dart run tool/build_legacy_denylist.dart <values.json> [--out <file>]';

final RegExp _opaque = RegExp(r'^[a-z0-9_]{1,64}$');

// ---- opacity of an id and a category (OI-056) ------------------------------
//
// An id and a category are written to the PUBLIC file, so neither may name
// what its entry hides. The scanner check at the end of the run reads the
// generated file the way the CI scan does, but it hashes whole tokens: it
// cannot see a value that sits inside a longer run-together id. The checks
// below compare the texts directly, in both directions, with case,
// separators and digits folded away. Nothing here prints a value, a piece of
// one, or the reason's subject: the message names entries only.

/// The characters that carry no identity of their own. An id, a category and
/// a value are compared with these (and with spaces) removed, so that
/// `brand_zephyr_mart`, `brandzephyrmart` and `brand.zephyr-mart` are one and
/// the same text to the comparison. It is the set the scanner itself cuts
/// words into pieces on (`lib/core/security/legacy_identity_scan.dart`).
final RegExp _separators = RegExp(r'[\s._\-/:@+$#%&?=]');

/// Latin and Arabic-Indic digits. Every comparison is made a second time with
/// the digits dropped, so that `old1shop` does not hide `oldshop` and the
/// sequence number of `brand_01` does not make the id look distinctive.
final RegExp _digits = RegExp(r'[0-9\u0660-\u0669\u06F0-\u06F9]');

/// The shortest piece of an id or a category that is compared with a value.
///
/// Five, because the file itself already publishes the first four characters
/// of every value as its `mask` -- which is why a value that normalises to
/// fewer than five characters is refused above. A four-character piece of an
/// id can therefore give away nothing the file does not already show, while
/// four characters are exactly what the generic words of an opaque id are
/// made of: `id`, `a`, `pkg` and the `host` of `host_01` all fold to four
/// characters or fewer and are never compared, so they stay allowed whatever
/// the values read. A lower bound would refuse `host_01` for any host value
/// that happens to hold "host"; a higher one would let a distinctive
/// seven-letter shop token through.
const int _minFragment = 5;

/// The shortest tail of a value -- the part the four-character `mask` does
/// not already publish -- that is compared with an id or a category. Two
/// characters would collide with almost any label by chance; three is the
/// shortest tail that, together with the mask, still spells a whole value
/// out.
const int _minMaskedTail = 3;

/// The words an opaque id or a category of this project is built from (the
/// categories of the committed list and their neighbours). A piece of a label
/// that these words alone can spell out says what KIND of value an entry
/// holds -- which every category does by design -- and is never compared with
/// a value: `api_host` has to stay usable for a host that contains "host",
/// `template_vendor` for a vendor name that contains "template", and
/// `brand_name_08` for anything at all.
///
/// The exemption relaxes the second direction only (a piece of a label found
/// inside a longer value). A label that spells a whole value out is refused
/// even when that value is one of these words, and so is a label that
/// completes the published mask. What it does let through is a value that is
/// itself nothing but a run of these words inside a longer value (a shop
/// called "StoreKey" in a host); that residue is the price of keeping the
/// project's own category names usable, and it is recorded here on purpose.
const Set<String> _opaqueVocabulary = <String>{
  'advertiser',
  'android',
  'api',
  'app',
  'apple',
  'assoc',
  'association',
  'brand',
  'bucket',
  'bundle',
  'cert',
  'certificate',
  'client',
  'contact',
  'current',
  'deep',
  'deeplink',
  'dev',
  'developer',
  'dir',
  'doc',
  'domain',
  'email',
  'facebook',
  'firebase',
  'google',
  'hex',
  'host',
  'id',
  'identity',
  'invite',
  'ios',
  'key',
  'kotlin',
  'launch',
  'legacy',
  'link',
  'login',
  'mail',
  'main',
  'maps',
  'meta',
  'name',
  'new',
  'number',
  'oauth',
  'old',
  'part',
  'path',
  'phone',
  'pkg',
  'prod',
  'profile',
  'project',
  'provisioning',
  'pubspec',
  'push',
  'retired',
  'reversed',
  'scheme',
  'secret',
  'sha',
  'sha1',
  'signing',
  'site',
  'splash',
  'staging',
  'storage',
  'store',
  'support',
  'team',
  'template',
  'test',
  'token',
  'topic',
  'url',
  'user',
  'vendor',
  'web',
  'website',
  'xmp',
};

/// True when [piece] is part of a text that [_opaqueVocabulary] words alone
/// spell out, one after another, the walk free to start and to end in the
/// middle of a word: `apihost` is `api` + `host`, `randnam` sits inside
/// `brand` + `name`, `packagebundleid` is three of them. A piece that needs
/// anything else (`oldshop`, `mystore`, `zephyrmart`) carries an identity and
/// is compared with the values.
bool _vocabularyOnly(String piece) {
  // the positions of [piece] a walk over the vocabulary can reach
  final reached = <int>{};
  final queue = <int>[];
  for (final w in _opaqueVocabulary) {
    if (w.contains(piece)) return true; // entirely inside one word
    for (var o = 0; o < w.length; o++) {
      final tail = w.substring(o);
      if (tail.length < piece.length && piece.startsWith(tail)) {
        if (reached.add(tail.length)) queue.add(tail.length);
      }
    }
  }
  while (queue.isNotEmpty) {
    final at = queue.removeLast();
    if (at == piece.length) return true;
    final rest = piece.substring(at);
    for (final w in _opaqueVocabulary) {
      if (w.startsWith(rest)) return true; // ends inside a word
      if (rest.startsWith(w) && reached.add(at + w.length)) {
        queue.add(at + w.length);
      }
    }
  }
  return false;
}

/// One common Latin form per Arabic letter, for the transliteration check in
/// [_givesAway]. The alef forms and the diacritics are already folded away by
/// `LegacyIdentityDenylist.normalize`.
const Map<int, String> _arabicLatin = <int, String>{
  0x0621: '',
  0x0626: 'y',
  0x0627: 'a',
  0x0628: 'b',
  0x0629: 'h',
  0x062A: 't',
  0x062B: 'th',
  0x062C: 'j',
  0x062D: 'h',
  0x062E: 'kh',
  0x062F: 'd',
  0x0630: 'dh',
  0x0631: 'r',
  0x0632: 'z',
  0x0633: 's',
  0x0634: 'sh',
  0x0635: 's',
  0x0636: 'd',
  0x0637: 't',
  0x0638: 'z',
  0x0639: 'a',
  0x063A: 'gh',
  0x0641: 'f',
  0x0642: 'q',
  0x0643: 'k',
  0x0644: 'l',
  0x0645: 'm',
  0x0646: 'n',
  0x0647: 'h',
  0x0648: 'w',
  0x0649: 'a',
  0x064A: 'y',
};

/// [s] folded the way the hash is (invisible characters removed, Arabic
/// folded, trimmed, lower-cased) and then with every separator and space
/// removed. The folding is the library's, never a second implementation.
String _squash(String s) =>
    LegacyIdentityDenylist.normalize(s).replaceAll(_separators, '');

/// The consonant skeleton of [latin]: lower-case letters only, the vowels
/// dropped, runs of one letter collapsed. Two spellings of one name
/// ("matjar alamal", "mtjr alaml") give the same skeleton.
String _skeleton(String latin) {
  final out = StringBuffer();
  var last = '';
  for (final c in latin.toLowerCase().split('')) {
    final u = c.codeUnitAt(0);
    if (u < 0x61 || u > 0x7A) continue;
    if (c == 'a' || c == 'e' || c == 'i' || c == 'o' || c == 'u') continue;
    if (c == last) continue;
    out.write(c);
    last = c;
  }
  return out.toString();
}

/// The skeleton of an Arabic [value], transliterated letter by letter, or an
/// empty string when the value holds no Arabic letter. It is a cheap, narrow
/// check: it catches an id that romanises the value (`brand_matjar_alamal`
/// for an Arabic shop name), not every possible romanisation.
String _arabicSkeleton(String value) {
  final folded = LegacyIdentityDenylist.normalize(value);
  var arabic = false;
  final latin = StringBuffer();
  for (final r in folded.runes) {
    final mapped = _arabicLatin[r];
    if (mapped != null) {
      arabic = true;
      latin.write(mapped);
    } else if (r >= 0x61 && r <= 0x7A) {
      latin.writeCharCode(r);
    }
  }
  return arabic ? _skeleton(latin.toString()) : '';
}

/// True when a piece of [label] of at least [_minFragment] characters occurs
/// in [text] and is more than [_opaqueVocabulary] can spell out.
///
/// Every starting position is tried with its LONGEST match; a shorter match
/// at the same position is a prefix of that one, and a prefix of a piece the
/// vocabulary spells out is spelled out by it too, so the longest match
/// decides.
bool _sharesFragment(String label, String text) {
  if (text.isEmpty) return false;
  for (var i = 0; i + _minFragment <= label.length; i++) {
    var end = i + _minFragment;
    if (!text.contains(label.substring(i, end))) continue;
    while (end < label.length && text.contains(label.substring(i, end + 1))) {
      end++;
    }
    if (_vocabularyOnly(label.substring(i, end))) continue;
    return true;
  }
  return false;
}

/// What one private value looks like to the opacity check: the folded forms
/// the comparison needs, never the value itself.
class _ValueShape {
  _ValueShape._(this.squashed, this.noDigits, this.maskedTail, this.skeleton);

  factory _ValueShape(String plain) {
    final squashed = _squash(plain);
    // the first four characters of the trimmed value: what the entry
    // publishes as its mask
    final head = _squash(String.fromCharCodes(plain.trim().runes.take(4)));
    final tail = head.isNotEmpty && squashed.startsWith(head)
        ? squashed.substring(head.length)
        : squashed;
    return _ValueShape._(squashed, squashed.replaceAll(_digits, ''), tail,
        _arabicSkeleton(plain));
  }

  /// The value, folded and with separators removed.
  final String squashed;

  /// [squashed] without digits.
  final String noDigits;

  /// What the published mask does not already show.
  final String maskedTail;

  /// The consonant skeleton of an Arabic value, else empty.
  final String skeleton;
}

/// Why [label] (an id or a category, both of which go into the public file)
/// must not be used by a list that holds [value], or null when it gives
/// nothing away. The phrase returned carries no text of the value.
String? _givesAway(String label, _ValueShape value) {
  final squashed = _squash(label);
  final noDigits = squashed.replaceAll(_digits, '');
  // The label spells the value out (`brandzephyrmart`, `zephyr_mart`). The
  // two forms overlap on purpose: for a value without digits either of them
  // catches it, a value that is mostly digits is caught by the first alone,
  // and neither takes the vocabulary exemption below -- a value that IS one
  // of those words is still refused inside a label.
  if (value.squashed.isNotEmpty && squashed.contains(value.squashed)) {
    return 'it spells out';
  }
  if (value.noDigits.length >= _minFragment &&
      noDigits.contains(value.noDigits)) {
    return 'once digits are dropped it spells out';
  }
  // the other direction: a distinctive piece of the label sits inside the
  // value (`host_oldshop`, `hostoldshop` or `old1shop` for a host value)
  if (_sharesFragment(squashed, value.squashed) ||
      _sharesFragment(noDigits, value.noDigits)) {
    return 'part of it occurs in';
  }
  // the four published characters plus the label would be the whole value
  if (value.maskedTail.length >= _minMaskedTail &&
      squashed.contains(value.maskedTail)) {
    return 'with the published mask it spells out';
  }
  if (value.skeleton.length >= _minFragment &&
      _skeleton(squashed).contains(value.skeleton)) {
    return 'it transliterates';
  }
  return null;
}

/// The tool, with its streams passed in so a test can run it.
int runBuildLegacyDenylist(List<String> args,
    {required StringSink out, required StringSink err}) {
  String? input;
  String? outPath;
  for (var i = 0; i < args.length; i++) {
    final a = args[i];
    if (a == '--out') {
      if (i + 1 >= args.length) return _fail(err, '--out needs a file');
      outPath = args[++i];
    } else if (a.startsWith('--')) {
      return _fail(err, 'unknown option $a');
    } else if (input == null) {
      input = a;
    } else {
      return _fail(err, 'one input file only');
    }
  }
  if (input == null) return _fail(err, 'no input file');

  final String text;
  try {
    text = File(input).readAsStringSync();
  } on FileSystemException {
    err.writeln('cannot read $input');
    return 2;
  }

  final Object? decoded;
  try {
    decoded = jsonDecode(text);
  } on FormatException {
    // the exception text quotes the source: say nothing of it
    err.writeln('the input is not valid JSON');
    return 2;
  }
  if (decoded is! List) {
    err.writeln(
        'the input must be a JSON list of {id, category, scope, value} objects');
    return 2;
  }
  if (decoded.isEmpty) {
    err.writeln('the list is empty');
    return 2;
  }

  final entries = <DenylistEntry>[];
  // the folded forms of the private values, for the opacity check below; no
  // plain value is kept
  final shapes = <_ValueShape>[];
  final idByHash = <String, String>{};
  final ids = <String>{};
  for (var i = 0; i < decoded.length; i++) {
    final item = decoded[i];
    if (item is! Map) {
      err.writeln('element $i is not an object');
      return 2;
    }
    final rawId = item['id'];
    final label = rawId is String && _opaque.hasMatch(rawId) ? rawId : null;
    final name = label ?? 'element $i';
    if (label == null) {
      err.writeln('$name: the id must match [a-z0-9_]{1,64}');
      return 2;
    }
    final category = item['category'];
    final scope = item['scope'];
    final value = item['value'];
    if (category is! String || !_opaque.hasMatch(category)) {
      err.writeln('$name: the category must match [a-z0-9_]{1,64}');
      return 2;
    }
    if (scope != 'hard' && scope != 'soft') {
      err.writeln('$name: the scope must be "hard" or "soft"');
      return 2;
    }
    if (value is! String || value.trim().isEmpty) {
      err.writeln('$name: the value must be a non-empty string');
      return 2;
    }
    const known = {'id', 'category', 'scope', 'value'};
    if (!known.containsAll(item.keys)) {
      err.writeln(
          '$name: unexpected field(s); only id, category, scope, value');
      return 2;
    }
    if (!ids.add(label)) {
      err.writeln('$name: the id is used twice');
      return 2;
    }
    if (LegacyIdentityDenylist.normalize(value).length < 5) {
      err.writeln('$name: the value is too short (at least five characters: '
          'a mask shows the first four)');
      return 2;
    }
    final DenylistEntry entry;
    try {
      entry = DenylistEntry.fromPlain(label, category, scope as String, value);
    } on ArgumentError catch (e) {
      // the message names the entry and never the value
      err.writeln('$name: ${e.message}');
      return 2;
    }
    final earlier = idByHash[entry.hash];
    if (earlier != null) {
      err.writeln('$name: the same value as $earlier');
      return 2;
    }
    idByHash[entry.hash] = label;
    entries.add(entry);
    shapes.add(_ValueShape(value));
  }

  final hard = entries.where((e) => e.isHard).length;
  if (hard == 0) {
    err.writeln('the list needs at least one "hard" entry');
    return 2;
  }

  // No id and no category may name what an entry hides -- its own value or
  // another entry's (OI-056). The ids and categories are the only free text
  // in the public file, so this runs before anything is built.
  for (var i = 0; i < entries.length; i++) {
    for (var j = 0; j < shapes.length; j++) {
      final byId = _givesAway(entries[i].id, shapes[j]);
      final reason = byId ?? _givesAway(entries[i].category, shapes[j]);
      if (reason == null) continue;
      final kind = byId == null ? 'category' : 'id';
      final whose = i == j ? 'its own value' : 'the value of ${entries[j].id}';
      err.writeln('${entries[i].id}: the $kind is not opaque: $reason $whose; '
          'the file is public, so use an opaque $kind such as brand_03');
      return 2;
    }
  }

  final list = LegacyIdentityDenylist(entries);
  final result =
      '${const JsonEncoder.withIndent(' ').convert(list.toJson())}\n';

  // The file is part of the tree the scanner reads: it must not hold a value
  // (an id such as brand_<name> would).
  final giveaways = {for (final h in list.scanText(result)) h.id};
  if (giveaways.isNotEmpty) {
    for (final id in giveaways) {
      err.writeln('$id: its value occurs in the generated file (in an id or '
          'a category); use opaque ids and categories such as brand_03');
    }
    return 2;
  }

  if (outPath == null) {
    out.write(result);
  } else {
    try {
      File(outPath).writeAsStringSync(result);
    } on FileSystemException {
      err.writeln('cannot write $outPath');
      return 2;
    }
  }
  err.writeln('${entries.length} entries ($hard hard, '
      '${entries.length - hard} soft)'
      '${outPath == null ? '' : ' written to $outPath'}');
  return 0;
}

int _fail(StringSink err, String message) {
  err.writeln(message);
  err.writeln(_usage);
  return 2;
}
