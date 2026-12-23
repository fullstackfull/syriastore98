import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/material.dart';
import 'package:syriapharmacy/core/config/merchant_presentation.dart';
import 'package:syriapharmacy/core/config/merchant_scope.dart';
import 'package:syriapharmacy/utill/images.dart';

/// This merchant's logo lockup (BR-9).
///
/// Every screen that used to draw the bundled `Images.logoWithNameImage`
/// draws this instead, so a generated app shows the shop's own logo without
/// any screen knowing where that URL comes from or what to do when it is
/// missing. The widget is a thin drawer: which URL belongs to which surface,
/// and whether a published URL is usable at all, is decided once in
/// [MerchantPresentation.logoFor].
///
/// What it guarantees to the caller:
/// - the merchant's **dark** logo on a dark surface when it published one,
///   otherwise its light logo (so a one-logo merchant keeps its logo at
///   night);
/// - the **bundled asset** whenever there is no usable URL, the merchant has
///   no document at all (a development or template build behaves exactly as
///   before), or the network image fails — never a broken-image box and never
///   an empty hole where the logo was;
/// - the same footprint in every one of those states: the placeholder shown
///   while the network image loads is the bundled asset at the caller's own
///   [height] / [width] / [fit], so nothing reflows when it arrives.
///
/// Dark mode is **not** the same thing as "on a coloured surface". The
/// merchant's `dark_logo_url` is its logo for a dark *theme*; a light-theme
/// screen that paints the logo onto a filled brand-coloured bar needs a
/// knocked-out lockup instead, which is an asset decision — such a call site
/// passes [fallbackAsset] (`Images.logoWithNameImageWhite`) and keeps that
/// behaviour for a build with no merchant logo. No call site does so today:
/// the white constant has zero uses in the app and the bundled file is in
/// fact a byte-identical copy of the coloured lockup
/// (docs/discovery/evidence/architecture/assets_inventory.md), so changing
/// the default here would change today's look for nobody's benefit.
///
/// `CachedNetworkImage` is the mechanism the app already uses for remote
/// images (`CustomImageWidget`), reused here rather than adding another. That
/// helper itself is not reused because its contract is wrong for a logo: it
/// forces `BoxFit.cover` and draws the grey product placeholder, both of which
/// would distort or replace the brand mark.
class MerchantLogo extends StatelessWidget {
  const MerchantLogo({
    super.key,
    this.height,
    this.width,
    this.fit,
    this.semanticsLabel,
    this.fallbackAsset = Images.logoWithNameImage,
  });

  /// Passed through to the image exactly as the call site had it, so this is a
  /// swap of the image source and not a change of layout. A null [fit] keeps
  /// `Image.asset`'s own default.
  final double? height;
  final double? width;
  final BoxFit? fit;

  /// Announced to a screen reader when given; omitted by default, because the
  /// call sites this replaced had no label and the logo is decorative beside
  /// the screen title.
  final String? semanticsLabel;

  /// The lockup drawn when this merchant has no usable logo URL, and while or
  /// instead of a network logo.
  final String fallbackAsset;

  @override
  Widget build(BuildContext context) {
    final bundled = Image.asset(
      fallbackAsset,
      height: height,
      width: width,
      fit: fit,
    );
    // Read at build time: the merchant is installed before the first frame and
    // does not change while the app runs (MerchantScope).
    final logo = MerchantScope.current.logoFor(Theme.of(context).brightness);

    final Widget image = logo == null
        ? bundled
        : CachedNetworkImage(
            imageUrl: logo.toString(),
            height: height,
            width: width,
            fit: fit,
            placeholder: (_, __) => bundled,
            errorWidget: (_, __, ___) => bundled,
          );

    if (semanticsLabel == null) return image;
    return Semantics(image: true, label: semanticsLabel, child: image);
  }
}
