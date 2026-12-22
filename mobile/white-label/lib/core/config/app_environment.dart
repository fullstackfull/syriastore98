/// Which deployment a binary was built for.
///
/// Set at build time with `--dart-define=APP_ENV=production` (or `staging`).
/// When nothing is passed the app behaves exactly as it did before this
/// class existed, which is the `development` profile: that keeps every
/// existing developer workflow working unchanged.
///
/// An unrecognised value resolves to [production]. Failing closed is
/// deliberate: a typo must never ship a build with developer conveniences
/// (such as the legacy "trust every TLS certificate" override) switched on.
///
/// A **release binary is always production**, whatever `APP_ENV` says (or
/// does not say): the Dart compiler sets `dart.vm.product` for release (AOT
/// product) builds, and [current] then ignores the define. A pipeline that
/// forgets `--dart-define=APP_ENV=production` therefore cannot ship the
/// developer TLS bypass; `tool/validate_build_config.dart` additionally makes
/// such a pipeline fail early (OI-030, BLD-2). Debug and profile builds, and
/// tests, keep honouring the define.
///
/// This file is deliberately free of Flutter imports so the command-line
/// tools and `dart compile exe` probes can use it.
enum AppEnvironment {
  development,
  staging,
  production;

  /// The `--dart-define` key.
  static const String defineKey = 'APP_ENV';

  /// Raw value supplied at build time, kept for diagnostics.
  static const String rawDefine =
      String.fromEnvironment(defineKey, defaultValue: 'development');

  /// True when this binary was compiled in release (product) mode.
  static const bool isReleaseBinary = bool.fromEnvironment('dart.vm.product');

  /// True when this binary was compiled in profile mode (`--profile`).
  static const bool isProfileBinary = bool.fromEnvironment('dart.vm.profile');

  /// The environment this binary was built for.
  static final AppEnvironment current =
      resolve(rawDefine, releaseBinary: isReleaseBinary);

  /// [parse], except that a release binary is always [production].
  static AppEnvironment resolve(String? value, {required bool releaseBinary}) =>
      releaseBinary ? production : parse(value);

  /// Whether a release binary replaced the requested environment, i.e. the
  /// define asked for something other than production.
  static bool overriddenForRelease(String? value,
          {required bool releaseBinary}) =>
      releaseBinary && parse(value) != production;

  static AppEnvironment parse(String? value) {
    switch (value?.trim().toLowerCase()) {
      case null:
      case '':
      case 'dev':
      case 'debug':
      case 'development':
        return development;
      case 'stage':
      case 'staging':
        return staging;
      case 'prod':
      case 'production':
      case 'release':
        return production;
      default:
        return production;
    }
  }

  bool get isProduction => this == production;
  bool get isStaging => this == staging;
  bool get isDevelopment => this == development;

  /// Whether the legacy global TLS bypass (`badCertificateCallback => true`
  /// in `main.dart`, `ignoreSsl` for downloads) may stay active.
  ///
  /// Never in production. The legacy app enabled it unconditionally; keeping
  /// it for non-production profiles preserves behaviour for developers who
  /// point the app at a test server with a self-signed certificate.
  bool get allowInsecureTls => !isProduction;

  /// Whether chatty diagnostics may be written to the device log.
  bool get verboseLogging => _isDebugBinary && !isProduction;

  static const bool _isDebugBinary = !isReleaseBinary && !isProfileBinary;
}
