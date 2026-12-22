import 'dart:collection';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:syriapharmacy/core/security/sha256.dart';

/// One file of a source tree under construction.
class TreeFile {
  TreeFile(List<int> bytes, {this.executable = false})
      : bytes = Uint8List.fromList(bytes);
  final Uint8List bytes;
  final bool executable;

  /// SHA-256 of the content, computed once (the file is immutable and shared
  /// between a template tree and the copies derived from it).
  String get hash => _hash ??= sha256Hex(bytes);
  String? _hash;
}

/// An in-memory source tree: relative POSIX paths -> bytes.
///
/// The generator works on a [FileTree] copy of the master template and writes
/// it out only at the end, so a failed generation leaves nothing behind and the
/// template on disk is never touched. Iteration order is always sorted, which
/// keeps every derived artefact (hash, archive, report) deterministic.
class FileTree {
  FileTree() : _files = SplayTreeMap<String, TreeFile>();

  FileTree.from(FileTree other)
      : _files = SplayTreeMap<String, TreeFile>.of(other._files);

  final SplayTreeMap<String, TreeFile> _files;

  Iterable<String> get paths => _files.keys;
  int get length => _files.length;
  bool has(String path) => _files.containsKey(path);

  TreeFile? file(String path) => _files[path];
  List<int>? bytes(String path) => _files[path]?.bytes;

  String? text(String path) {
    final b = _files[path]?.bytes;
    return b == null ? null : utf8.decode(b);
  }

  /// True for a relative POSIX path the tree can hold: no empty, `.` or `..`
  /// segment (so no absolute path, no doubled slash) and no backslash.
  static bool isSafePath(String path) =>
      path.isNotEmpty &&
      !path.contains('\\') &&
      !path.split('/').any((s) => s.isEmpty || s == '.' || s == '..');

  static void _check(String path) {
    if (!isSafePath(path)) {
      throw ArgumentError('unsafe tree path: "$path"');
    }
  }

  void write(String path, List<int> bytes, {bool executable = false}) {
    _check(path);
    _files[path] = TreeFile(bytes, executable: executable);
  }

  /// Writes UTF-8 text with LF line endings and a trailing newline.
  void writeText(String path, String text, {bool executable = false}) {
    var t = text.replaceAll('\r\n', '\n');
    if (!t.endsWith('\n')) t = '$t\n';
    write(path, utf8.encode(t), executable: executable);
  }

  void delete(String path) => _files.remove(path);

  /// Removes every file under [prefix] (a directory path ending in `/`).
  int deleteUnder(String prefix) {
    final doomed = _files.keys.where((p) => p.startsWith(prefix)).toList();
    doomed.forEach(_files.remove);
    return doomed.length;
  }

  Iterable<String> under(String prefix) =>
      _files.keys.where((p) => p.startsWith(prefix));

  /// SHA-256 over the sorted (path, executable bit, content hash) lines.
  String contentHash() {
    final b = StringBuffer();
    _files.forEach((path, f) {
      b
        ..write(path)
        ..write('\u0000')
        ..write(f.executable ? 'x' : '-')
        ..write('\u0000')
        ..write(f.hash)
        ..write('\n');
    });
    return sha256OfString(b.toString());
  }

  /// Hash of one file's content.
  String hashOf(String path) => _files[path]!.hash;

  /// Writes the tree below [dir]. The directory must not exist or must be
  /// empty; nothing outside it is touched.
  void writeTo(Directory dir) {
    if (dir.existsSync() && dir.listSync().isNotEmpty) {
      throw StateError('output directory ${dir.path} is not empty');
    }
    dir.createSync(recursive: true);
    final root = directoryBase(dir);
    _files.forEach((path, f) {
      final file = File('$root/$path')..createSync(recursive: true);
      file.writeAsBytesSync(f.bytes);
      if (f.executable && !Platform.isWindows) {
        Process.runSync('chmod', ['755', file.path]);
      }
    });
  }

  /// Reads every regular file below [root]. Symbolic links and anything that is
  /// not a regular file are refused (a verifier must not follow a link out of
  /// the tree it was asked to check).
  static FileTree readDirectory(Directory root) {
    final paths = listRegularFiles(root, onLink: (link) {
      throw StateError('symbolic link in the tree: ${clipName(link)}');
    }, onSpecial: (path) {
      throw StateError(
          '"${clipName(path)}" is not a regular file (a pipe, socket or '
          'device); it is never read');
    });
    return read(root, paths);
  }

  /// Reads [relativePaths] (POSIX, relative to [root]) from disk.
  ///
  /// Only regular files are read, and none is opened before its type is known:
  ///  * a symbolic link at the path throws a [StateError] (the target could be
  ///    any file the process can read);
  ///  * so does a file reached through a symbolic link in one of its parent
  ///    directories when that leaves [root] (the error names the relative
  ///    path, never the target);
  ///  * a directory, named pipe, socket or device at the path throws a
  ///    [StateError] too: opening a pipe blocks forever;
  ///  * a name that cannot be a tree path (a backslash, an empty or dot
  ///    segment) throws a [StateError] that names it;
  ///  * a path that no longer exists is skipped (git can list a file deleted
  ///    in the work tree).
  ///
  /// The executable flag comes from [executable] (path -> flag, e.g. git's
  /// recorded mode) when given, and is `false` for a path it does not name;
  /// without it the permission bits on disk decide.
  ///
  /// With [normalizeLineEndings] a TEXT file is read with LF endings, so the
  /// same commit gives the same tree on a CRLF checkout. Text means: no NUL
  /// byte in the first 8 KiB and valid UTF-8 as a whole; everything else
  /// (images, fonts, archives, other encodings) keeps its bytes. Only a CR
  /// directly before an LF is removed: a lone CR is content and is kept. A
  /// path that starts with one of [preserveLineEndings] (e.g. upstream licence
  /// texts that are published with CRLF) keeps its bytes whatever they are.
  static FileTree read(
    Directory root,
    Iterable<String> relativePaths, {
    Map<String, bool>? executable,
    bool normalizeLineEndings = false,
    Iterable<String> preserveLineEndings = const <String>[],
  }) {
    final tree = FileTree();
    final base = directoryBase(root);
    final preserve = preserveLineEndings.toList();
    // The root's real path and, per directory already checked, whether it
    // lies inside it: a link in a PARENT directory is followed by the OS
    // before any check on the last path segment could see it.
    String? realBase;
    final parentInside = <String, bool>{};
    for (final rel in relativePaths) {
      if (!isSafePath(rel)) {
        throw StateError('"${clipName(rel)}" is not a path the tree can hold '
            '(a backslash, an empty segment, "." or ".."); it is not read');
      }
      final path = '$base/$rel';
      final type = FileSystemEntity.typeSync(path, followLinks: false);
      if (type == FileSystemEntityType.notFound) {
        continue;
      }
      if (type == FileSystemEntityType.link) {
        throw StateError(
            '"${clipName(rel)}" is a symbolic link; links are never followed');
      }
      if (type != FileSystemEntityType.file) {
        throw StateError('"${clipName(rel)}" is not a regular file (it is a '
            '${type == FileSystemEntityType.directory ? 'directory' : 'pipe, socket or device'}); '
            'it is never read');
      }
      final parent = path.substring(0, path.lastIndexOf('/'));
      final inside = parentInside.putIfAbsent(parent, () {
        try {
          final real = _posix(Directory(parent).resolveSymbolicLinksSync());
          final top =
              realBase ??= _posix(Directory(base).resolveSymbolicLinksSync());
          return real == top ||
              real.startsWith(top.endsWith('/') ? top : '$top/');
        } on FileSystemException {
          return false;
        }
      });
      if (!inside) {
        throw StateError(
            '"${clipName(rel)}" is reached through a symbolic link that '
            'leaves the template; links are never followed');
      }
      final f = File(path);
      final isExecutable = executable != null
          ? executable[rel] ?? false
          : !Platform.isWindows && (f.statSync().mode & 0x49) != 0;
      List<int> bytes = f.readAsBytesSync();
      if (normalizeLineEndings && !preserve.any(rel.startsWith)) {
        bytes = _crlfToLf(bytes);
      }
      tree.write(rel, bytes, executable: isExecutable);
    }
    return tree;
  }
}

String _posix(String path) =>
    Platform.isWindows ? path.replaceAll(r'\', '/') : path;

/// [bytes] with every CRLF turned into LF when they are text (see
/// [FileTree.read]); anything else, and a lone CR, is returned as it is.
List<int> _crlfToLf(List<int> bytes) {
  if (!bytes.contains(13) || !_isText(bytes)) {
    return bytes;
  }
  final out = <int>[];
  for (var i = 0; i < bytes.length; i++) {
    if (bytes[i] == 13 && i + 1 < bytes.length && bytes[i + 1] == 10) {
      continue;
    }
    out.add(bytes[i]);
  }
  return out;
}

bool _isText(List<int> bytes) {
  final head = bytes.length < 8192 ? bytes.length : 8192;
  for (var i = 0; i < head; i++) {
    if (bytes[i] == 0) {
      return false;
    }
  }
  try {
    utf8.decode(bytes);
    return true;
  } on FormatException {
    return false;
  }
}

/// [name] cut to at most [max] characters, ending in "..." when it was cut:
/// a file or directory name echoed in a message must not be able to flood a
/// log.
String clipName(String name, [int max = 80]) =>
    name.length <= max ? name : '${name.substring(0, max - 3)}...';

/// The absolute path of [dir] without a trailing separator. A directory may be
/// given relative to the working directory, with `./`, with `..` or with
/// trailing slashes; every path the tool builds from it starts with this.
String directoryBase(Directory dir) {
  var path = dir.absolute.path;
  if (Platform.isWindows) {
    path = path.replaceAll(r'\', '/');
  }
  while (path.length > 1 && path.endsWith('/')) {
    path = path.substring(0, path.length - 1);
  }
  return path;
}

/// The POSIX paths, relative to [root] and sorted, of the regular files below
/// it. [root] can be spelled any way [directoryBase] accepts. A symbolic link
/// is never followed: [onLink] is called with its relative path (it may throw
/// to refuse the tree). Anything else that is neither a regular file nor a
/// directory (a named pipe, a socket, a device) is never returned and never
/// opened, because reading it can block forever: [onSpecial] is called with
/// its relative path (it may throw to refuse the tree); without it the entry
/// is skipped.
List<String> listRegularFiles(Directory root,
    {required void Function(String relativeLink) onLink,
    void Function(String relativePath)? onSpecial}) {
  final base = directoryBase(root);
  final prefix = base.endsWith('/') ? base : '$base/';
  final paths = <String>[];
  // List through the normalised absolute path so that every entry starts with
  // exactly [prefix], whatever the caller's spelling of the directory.
  for (final e
      in Directory(base).listSync(recursive: true, followLinks: false)) {
    final raw = e.path.substring(prefix.length);
    final rel = Platform.isWindows ? raw.replaceAll(r'\', '/') : raw;
    if (e is Link) {
      onLink(rel);
    } else if (e is File) {
      // `listSync` reports a pipe, a socket and a device as a File.
      if (FileSystemEntity.typeSync(e.path, followLinks: false) ==
          FileSystemEntityType.file) {
        paths.add(rel);
      } else {
        onSpecial?.call(rel);
      }
    }
  }
  paths.sort();
  return paths;
}
