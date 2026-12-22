import 'secret_shapes.dart';

/// The most characters of input-derived text a message or a field may carry.
const int echoLimit = 60;

/// What stands in for a secret-shaped fragment.
const String redactedMarker = '<redacted>';

// Separators between "words" of an echoed text: whitespace, commas, quotes and
// brackets (not "/", "+" or "=", which base64 and URLs contain). A
// secret-shaped word is replaced on its own so the rest of the text stays
// readable.
final RegExp _word = RegExp(r'''[^\s\\,;"'<>()\[\]{}]+''');
final RegExp _unsafe = RegExp(r'[\u0000-\u001f\u007f-\u009f  ]');

/// [value] as text that is safe to put into a message, a field name or a report
/// that ends up in a CI log (second review 43): control characters (a line
/// break could forge a log line) become `?`, a word that looks like secret
/// material (see [looksLikeSecretValue]) becomes `<redacted>`, and the result is
/// at most [max] characters long, cut with an ellipsis.
///
/// The secret check runs on the whole text before it is cut, so a secret that
/// starts before the cut is replaced rather than echoed as a prefix. A secret
/// that spans lines (an armoured key, a wrapped base64 block) cannot be cut out
/// word by word: all of the text is replaced, as it is when anything
/// secret-shaped is left after the words were replaced.
String safeEcho(Object? value, {int max = echoLimit}) {
  final raw = '$value';
  var text = raw;
  if (looksLikeBlockSecret(raw)) {
    text = redactedMarker;
  } else if (looksLikeSecretValue(raw)) {
    final words = raw.replaceAllMapped(
        _word, (m) => looksLikeSecretValue(m[0]!) ? redactedMarker : m[0]!);
    text = looksLikeSecretValue(words) ? redactedMarker : words;
  }
  text = text.replaceAll(_unsafe, '?');
  final runes = text.runes;
  if (runes.length <= max) return text;
  return '${String.fromCharCodes(runes.take(max < 2 ? 0 : max - 1))}…';
}
