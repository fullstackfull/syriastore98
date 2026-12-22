import 'dart:io';

import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/common/basewidget/merchant_logo.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/core/config/merchant_presentation.dart';
import 'package:syriapharmacy/core/config/merchant_runtime_config.dart';
import 'package:syriapharmacy/core/config/merchant_scope.dart';
import 'package:syriapharmacy/theme/dark_theme.dart';
import 'package:syriapharmacy/theme/light_theme.dart';
import 'package:syriapharmacy/utill/images.dart';

/// `MerchantLogo` must draw **this** merchant's logo, and must never leave a
/// hole or a broken-image box where the logo was (BR-9).
///
/// Every URL here is fictional. No test may reach a host: [_NoNetwork] makes
/// creating an HTTP client an immediate failure, so a widget that tried to
/// fetch would fail the test instead of quietly talking to the internet
/// (CLAUDE.md: no real side effects in tests). The network paths are therefore
/// exercised through the builders the caching package itself calls — which is
/// also the only way to test the failure branch deterministically.
class _NoNetwork extends HttpOverrides {
  @override
  HttpClient createHttpClient(SecurityContext? context) =>
      throw StateError('a test tried to reach the network');
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  const lightUrl = 'https://cdn.acme.example/logo.png';
  const darkUrl = 'https://cdn.acme.example/logo-dark.png';
  const otherUrl = 'https://cdn.zephyr.example/mark.svg.png';

  final build = AppBuildConfig.current;

  MerchantPresentation merchant(Map<String, Object?> branding) =>
      MerchantPresentation(
        config: MerchantRuntimeConfig.fromJson(<String, Object?>{
          'schema_version': 1,
          'store': const <String, Object?>{
            'key': 'acme-shop',
            'display_name': 'Acme Shop',
          },
          'api': const <String, Object?>{
            'base_url': 'https://api.acme.example'
          },
          'branding': branding,
        }, source: MerchantConfigOrigin.bundled),
        build: build,
      );

  late HttpOverrides? previousOverrides;
  setUp(() {
    previousOverrides = HttpOverrides.current;
    HttpOverrides.global = _NoNetwork();
  });
  tearDown(() {
    HttpOverrides.global = previousOverrides;
    MerchantScope.reset();
  });

  /// The logo on a page, in the theme the app really ships.
  Future<void> pump(WidgetTester tester, Widget logo,
          {bool night = false}) async =>
      tester.pumpWidget(MaterialApp(
        theme: night ? dark() : light(),
        home: Scaffold(body: Center(child: logo)),
      ));

  /// The asset the bundled `Image` draws, or null when none is drawn.
  String? drawnAsset(WidgetTester tester) {
    final images = tester.widgetList<Image>(find.byType(Image));
    for (final image in images) {
      final provider = image.image;
      if (provider is AssetImage) return provider.assetName;
      if (provider is ExactAssetImage) return provider.assetName;
    }
    return null;
  }

  /// The URL the caching network image was asked for, or null when the widget
  /// did not ask for one at all.
  String? requestedUrl(WidgetTester tester) {
    final found = find.byType(CachedNetworkImage);
    if (found.evaluate().isEmpty) return null;
    return tester.widget<CachedNetworkImage>(found).imageUrl;
  }

  group('which logo is drawn', () {
    testWidgets('a build with no merchant document draws the bundled lockup',
        (tester) async {
      await pump(tester, const MerchantLogo(height: 50, width: 140));

      expect(requestedUrl(tester), isNull,
          reason: 'nothing to fetch, so nothing is fetched');
      expect(drawnAsset(tester), Images.logoWithNameImage);
    });

    testWidgets("the merchant's light logo in a light theme", (tester) async {
      MerchantScope.install(merchant(const {
        'logo_url': lightUrl,
        'dark_logo_url': darkUrl,
      }));
      await pump(tester, const MerchantLogo(height: 50, width: 140));

      expect(requestedUrl(tester), lightUrl);
    });

    testWidgets("the merchant's dark logo in a dark theme", (tester) async {
      MerchantScope.install(merchant(const {
        'logo_url': lightUrl,
        'dark_logo_url': darkUrl,
      }));
      await pump(tester, const MerchantLogo(height: 50, width: 140),
          night: true);

      expect(requestedUrl(tester), darkUrl);
    });

    testWidgets(
        'a merchant with only a light logo keeps it in a dark theme '
        'instead of losing its logo', (tester) async {
      MerchantScope.install(merchant(const {'logo_url': lightUrl}));
      await pump(tester, const MerchantLogo(height: 50, width: 140),
          night: true);

      expect(requestedUrl(tester), lightUrl);
    });

    testWidgets('a URL padded with whitespace is still the merchant\'s logo',
        (tester) async {
      // A document may carry a padded value; socialLinks already trimmed, so
      // the shared rule must too, rather than dropping the merchant's logo
      // over two spaces.
      MerchantScope.install(merchant(const {'logo_url': '  $lightUrl  '}));
      await pump(tester, const MerchantLogo(height: 50, width: 140));

      expect(requestedUrl(tester), lightUrl);
    });

    testWidgets('a dark logo alone is not used on a light surface',
        (tester) async {
      MerchantScope.install(merchant(const {'dark_logo_url': darkUrl}));
      await pump(tester, const MerchantLogo(height: 50, width: 140));

      expect(requestedUrl(tester), isNull);
      expect(drawnAsset(tester), Images.logoWithNameImage);
    });
  });

  group('a URL this app cannot use is ignored', () {
    // The same rule MerchantPresentation.socialLinks applies: absolute https
    // with a host, or it does not exist.
    for (final entry in const <String, String>{
      'cleartext http': 'http://cdn.acme.example/logo.png',
      'a relative path': '/assets/logo.png',
      'a bare file name': 'logo.png',
      'another scheme': 'ftp://cdn.acme.example/logo.png',
      'a scheme with no host': 'https:///logo.png',
      'malformed beyond parsing': 'https://[not-an-address',
      'not even a scheme': '://cdn.acme.example/logo.png',
      'blank': '   ',
    }.entries) {
      testWidgets('${entry.key} draws the bundled lockup', (tester) async {
        MerchantScope.install(merchant({'logo_url': entry.value}));
        await pump(tester, const MerchantLogo(height: 50, width: 140));

        expect(requestedUrl(tester), isNull, reason: entry.value);
        expect(drawnAsset(tester), Images.logoWithNameImage);
      });
    }

    testWidgets('an unusable dark logo falls back to the light one at night',
        (tester) async {
      MerchantScope.install(merchant(const {
        'logo_url': lightUrl,
        'dark_logo_url': 'http://cdn.acme.example/logo-dark.png',
      }));
      await pump(tester, const MerchantLogo(height: 50, width: 140),
          night: true);

      expect(requestedUrl(tester), lightUrl);
    });
  });

  group('nothing is ever missing on the screen', () {
    /// The widget the caching package draws for [branch] (`placeholder` while
    /// the fetch runs, `errorWidget` when it failed), rendered under exactly
    /// the constraints the real one had.
    Future<Size> renderBranch(WidgetTester tester, String branch) async {
      final element = tester.element(find.byType(CachedNetworkImage));
      final widget =
          tester.widget<CachedNetworkImage>(find.byType(CachedNetworkImage));
      final built = branch == 'error'
          ? widget.errorWidget!(element, widget.imageUrl, Exception('no route'))
          : widget.placeholder!(element, widget.imageUrl);
      await pump(tester, built);
      return tester.getSize(find.byType(Image));
    }

    testWidgets('a failed fetch falls back to the asset, same footprint',
        (tester) async {
      // The size the merchant-less build draws: the footprint to preserve.
      await pump(tester, const MerchantLogo(height: 50, width: 140));
      final bundled = tester.getSize(find.byType(Image));
      expect(bundled, const Size(140, 50));

      MerchantScope.install(merchant(const {'logo_url': lightUrl}));
      await pump(tester, const MerchantLogo(height: 50, width: 140));
      expect(requestedUrl(tester), lightUrl);

      final failed = await renderBranch(tester, 'error');
      expect(drawnAsset(tester), Images.logoWithNameImage,
          reason: 'a broken URL shows the lockup, not a broken-image box');
      expect(failed, bundled, reason: 'no layout jump when the fetch fails');
    });

    testWidgets('the loading placeholder occupies the same space',
        (tester) async {
      await pump(tester, const MerchantLogo(height: 50, width: 140));
      final bundled = tester.getSize(find.byType(Image));

      MerchantScope.install(merchant(const {'logo_url': lightUrl}));
      await pump(tester, const MerchantLogo(height: 50, width: 140));

      final loading = await renderBranch(tester, 'placeholder');
      expect(drawnAsset(tester), Images.logoWithNameImage);
      expect(loading, bundled, reason: 'no layout jump while it loads');
    });

    testWidgets('the caller keeps its own height, width and fit',
        (tester) async {
      MerchantScope.install(merchant(const {'logo_url': lightUrl}));
      await pump(tester,
          const MerchantLogo(height: 140, width: 150, fit: BoxFit.scaleDown));

      final network =
          tester.widget<CachedNetworkImage>(find.byType(CachedNetworkImage));
      expect(network.height, 140);
      expect(network.width, 150);
      expect(network.fit, BoxFit.scaleDown);

      // and the fallback the same, so the two cannot disagree
      await renderBranch(tester, 'error');
      final asset = tester.widget<Image>(find.byType(Image));
      expect(asset.height, 140);
      expect(asset.width, 150);
      expect(asset.fit, BoxFit.scaleDown);
    });

    testWidgets('a URL that parses but cannot resolve still shows the lockup',
        (tester) async {
      // Where the validation rule stops: `https://  /x` parses, with a host
      // of `%20%20`, so it passes the same check socialLinks applies and is
      // handed to the image. Nothing is lost — the fetch fails and the error
      // branch draws the bundled lockup — which is why the rule is kept
      // identical to socialLinks instead of being tightened only here.
      MerchantScope.install(
          merchant(const {'logo_url': 'https://  /logo.png'}));
      await pump(tester, const MerchantLogo(height: 50, width: 140));
      expect(requestedUrl(tester), isNotNull);

      await renderBranch(tester, 'error');
      expect(drawnAsset(tester), Images.logoWithNameImage);
    });

    testWidgets('a label is announced only when the call site asks for one',
        (tester) async {
      // The six call sites this replaced had no label, so the default must
      // add no semantics node either (requirement: keep semantics as they
      // are today).
      await pump(tester, const MerchantLogo(height: 50, width: 140));
      expect(find.bySemanticsLabel('Acme Shop logo'), findsNothing);

      await pump(
          tester,
          const MerchantLogo(
              height: 50, width: 140, semanticsLabel: 'Acme Shop logo'));
      expect(find.bySemanticsLabel('Acme Shop logo'), findsOneWidget);
    });

    testWidgets('a coloured surface can keep its knocked-out lockup',
        (tester) async {
      // The merchant's dark-mode logo is not a white-on-colour logo: a call
      // site that paints onto a filled brand bar names its own fallback asset
      // and that is what a build with no merchant logo keeps drawing.
      await pump(
          tester,
          const MerchantLogo(
              fallbackAsset: Images.logoWithNameImageWhite, height: 24));
      expect(drawnAsset(tester), Images.logoWithNameImageWhite);
    });
  });

  group('one merchant never shows another merchant\'s logo', () {
    testWidgets('installing a second merchant replaces the first entirely',
        (tester) async {
      MerchantScope.install(merchant(const {'logo_url': lightUrl}));
      await pump(tester, const MerchantLogo(height: 50, width: 140));
      expect(requestedUrl(tester), lightUrl);

      MerchantScope.install(merchant(const {'logo_url': otherUrl}));
      await pump(tester, const MerchantLogo(height: 50, width: 140));
      expect(requestedUrl(tester), otherUrl);
      expect(requestedUrl(tester), isNot(contains('acme')));

      MerchantScope.reset();
      await pump(tester, const MerchantLogo(height: 50, width: 140));
      expect(requestedUrl(tester), isNull);
      expect(drawnAsset(tester), Images.logoWithNameImage);
    });
  });

  group('the rule lives in MerchantPresentation, not in the widget', () {
    test('logoFor applies the same rule as socialLinks', () {
      final acme = merchant(const {
        'logo_url': lightUrl,
        'dark_logo_url': darkUrl,
      });
      expect(acme.logoFor(Brightness.light).toString(), lightUrl);
      expect(acme.logoFor(Brightness.dark).toString(), darkUrl);

      final cleartext = merchant(const {
        'logo_url': 'http://cdn.acme.example/logo.png',
      });
      expect(cleartext.logoFor(Brightness.light), isNull);
      expect(cleartext.logoFor(Brightness.dark), isNull);

      // the shared validator, used by both consumers
      expect(MerchantPresentation.publishedUrl(lightUrl).toString(), lightUrl);
      // The document's own parser already trims (`_string`), so this is the
      // only place the shared rule's own trim is observable: any other caller
      // handing it a padded string must get the URL, not null.
      expect(MerchantPresentation.publishedUrl('  $lightUrl  ').toString(),
          lightUrl);
      expect(MerchantPresentation.publishedUrl('http://a.example'), isNull);
      expect(MerchantPresentation.publishedUrl('a.example/x'), isNull);
      expect(MerchantPresentation.publishedUrl(null), isNull);
      expect(MerchantPresentation.publishedUrl(' '), isNull);
    });

    test('a merchant with no branding has no logo', () {
      final bare = merchant(const <String, Object?>{});
      expect(bare.logoFor(Brightness.light), isNull);
      expect(bare.logoFor(Brightness.dark), isNull);
    });
  });
}
