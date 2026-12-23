import 'dart:async';
import 'dart:io';

/// A named pipe at [path] with a background writer that completes the moment
/// anything opens the pipe for reading. A tool that wrongly reads the pipe
/// therefore gets the bytes "leaked" instead of blocking the test process
/// forever (a synchronous read cannot be interrupted by a test timeout), and
/// one that never opens it leaves the writer blocked, which [wasOpened] shows.
class Fifo {
  Fifo._(this.path, this._writer);

  final String path;
  final Process _writer;

  /// Null where `mkfifo` is not available (Windows, restricted containers).
  static Future<Fifo?> create(String path) async {
    if (Platform.isWindows) {
      return null;
    }
    try {
      if (Process.runSync('mkfifo', [path]).exitCode != 0) {
        return null;
      }
    } on ProcessException {
      return null;
    }
    final writer =
        await Process.start('sh', ['-c', r'echo leaked > "$0"', path]);
    return Fifo._(path, writer);
  }

  /// True when something opened the pipe for reading while we watched.
  Future<bool> wasOpened() => Future.any<bool>([
        _writer.exitCode.then((_) => true),
        Future<bool>.delayed(const Duration(milliseconds: 400), () => false),
      ]);

  void dispose() {
    _writer.kill(ProcessSignal.sigkill);
    try {
      File(path).deleteSync();
    } on FileSystemException {
      // already gone
    }
  }
}

/// A Unix domain socket file at [path]; null where sockets of that kind cannot
/// be bound.
Future<ServerSocket?> bindUnixSocket(String path) async {
  if (Platform.isWindows) {
    return null;
  }
  try {
    return await ServerSocket.bind(
        InternetAddress(path, type: InternetAddressType.unix), 0);
  } on Object {
    return null;
  }
}
