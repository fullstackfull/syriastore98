import 'dart:convert';

import 'package:flutter/foundation.dart';

import 'app_build_config.dart';
import 'config_issue.dart';
import 'merchant_runtime_config.dart';

/// Something that can produce a merchant configuration.
///
/// Today there are two implementations: a bundled JSON asset (for a merchant
/// build that ships its configuration) and an in-memory one (tests, legacy
/// fallback). A Store Syria remote source will be a third implementation
/// behind this same interface once the backend publishes the endpoint; it is
/// intentionally absent now (docs/integration/INTEGRATION-DEFERRED-WORK.md).
abstract interface class MerchantConfigSource {
  /// Who this source speaks for; used to attribute a failure to load.
  MerchantConfigOrigin get origin;

  /// Returns `null` when this source has nothing (missing asset, no cache).
  /// May throw when what it holds is unreadable (a corrupt document):
  /// [MerchantConfigResolver] records that in `rejected` and moves on, so a
  /// caller of `load()` outside the resolver must be prepared to catch.
  Future<MerchantRuntimeConfig?> load();
}

class StaticMerchantConfigSource implements MerchantConfigSource {
  const StaticMerchantConfigSource(this.config);
  final MerchantRuntimeConfig? config;

  @override
  MerchantConfigOrigin get origin =>
      config?.source ?? MerchantConfigOrigin.buildFallback;

  @override
  Future<MerchantRuntimeConfig?> load() async => config;
}

/// Reads a JSON document through an injectable loader so it can be driven by
/// `rootBundle.loadString` in the app and by a plain function in tests.
class JsonMerchantConfigSource implements MerchantConfigSource {
  const JsonMerchantConfigSource({
    required this.location,
    required this.loadString,
    this.origin = MerchantConfigOrigin.bundled,
  });

  final String location;
  final Future<String> Function(String location) loadString;
  @override
  final MerchantConfigOrigin origin;

  @override
  Future<MerchantRuntimeConfig?> load() async {
    final String raw;
    try {
      raw = await loadString(location);
    } catch (_) {
      return null; // a missing bundled file is "no config", not a crash
    }
    final decoded = jsonDecode(raw); // FormatException: corrupt document
    if (decoded is! Map) {
      throw const FormatException('the document root is not a JSON object');
    }
    return MerchantRuntimeConfig.fromJson(
      decoded.map((k, v) => MapEntry(k.toString(), v)),
      source: origin,
    );
  }
}

/// The outcome of resolving configuration, including why a candidate was
/// rejected, so startup diagnostics can say exactly what happened.
class MerchantConfigResolution {
  const MerchantConfigResolution({
    required this.config,
    required this.issues,
    required this.rejected,
  });

  final MerchantRuntimeConfig config;

  /// Validation issues of the ACCEPTED config (warnings only; errors reject).
  final List<ConfigIssue> issues;

  /// Candidates that were rejected, in the order tried: loaded but failed
  /// validation or the store binding, or unreadable (`source_unreadable`).
  final List<MapEntry<MerchantConfigOrigin, List<ConfigIssue>>> rejected;

  bool get usedFallback => config.source == MerchantConfigOrigin.buildFallback;
}

/// Tries sources in order and returns the first configuration that validates
/// without errors; otherwise the build-time fallback. Never throws on data.
class MerchantConfigResolver {
  const MerchantConfigResolver({
    required this.build,
    required this.sources,
  });

  final AppBuildConfig build;
  final List<MerchantConfigSource> sources;

  Future<MerchantConfigResolution> resolve() async {
    final rejected = <MapEntry<MerchantConfigOrigin, List<ConfigIssue>>>[];
    for (final source in sources) {
      MerchantRuntimeConfig? candidate;
      try {
        candidate = await source.load();
      } catch (error) {
        // Only the error TYPE is reported: a FormatException message quotes
        // a snippet of the document, which must not reach logs.
        final issue = ConfigIssue.error('source_unreadable',
            'a ${source.origin.name} configuration source could not be read (${error.runtimeType})');
        debugPrint('merchant config: ${issue.message}');
        rejected.add(MapEntry(source.origin, <ConfigIssue>[issue]));
        continue;
      }
      if (candidate == null) continue;
      // The published key is trimmed when parsed; compare like with like. A
      // blank STORE_KEY means "not bound", exactly as an empty one does.
      final boundKey = build.storeKey.trim();
      final issues = <ConfigIssue>[
        ...candidate.validate(requireHttps: build.environment.isProduction),
        if (boundKey.isNotEmpty && candidate.storeKey != boundKey)
          const ConfigIssue.error('store_key_mismatch',
              'the configuration is for a different store than this build is bound to',
              field: 'store.key'),
      ];
      if (issues.hasErrors) {
        rejected.add(MapEntry(candidate.source, issues));
        continue;
      }
      return MerchantConfigResolution(
          config: candidate, issues: issues, rejected: rejected);
    }
    final fallback = MerchantRuntimeConfig.fallback(build);
    return MerchantConfigResolution(
      config: fallback,
      issues: const <ConfigIssue>[],
      rejected: rejected,
    );
  }
}
