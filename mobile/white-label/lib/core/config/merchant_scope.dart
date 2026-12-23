import 'package:flutter/widgets.dart';

import 'app_build_config.dart';
import 'merchant_presentation.dart';
import 'merchant_runtime_config.dart';

/// The merchant this build serves (P3-1).
///
/// A generated app is one merchant's app: the runtime document is resolved
/// once at startup and never changes while the app runs, so the screens read
/// it from here instead of each one threading it through its constructors.
/// Until the startup installs it — and in a development build without a
/// merchant document — [current] is the template's own presentation, which
/// reproduces the behaviour the app had before P3-1.
///
/// Tests install a merchant with [install] and must call [reset] afterwards.
abstract final class MerchantScope {
  static MerchantPresentation? _installed;

  /// The merchant in force.
  static MerchantPresentation get current =>
      _installed ??= MerchantPresentation(
        config: MerchantRuntimeConfig.fallback(AppBuildConfig.current),
        build: AppBuildConfig.current,
      );

  /// Installs the resolved merchant (called once, by the startup).
  static void install(MerchantPresentation presentation) =>
      _installed = presentation;

  /// Back to a build without a merchant document.
  static void reset() => _installed = null;

  /// The merchant's name in the language the widget tree is showing.
  static String nameIn(BuildContext context) {
    final locale = Localizations.maybeLocaleOf(context);
    return current.nameFor(locale?.languageCode ?? '');
  }
}
