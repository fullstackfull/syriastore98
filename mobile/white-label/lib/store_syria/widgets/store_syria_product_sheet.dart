import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:syriapharmacy/common/basewidget/custom_button_widget.dart';
import 'package:syriapharmacy/common/basewidget/custom_image_widget.dart';
import 'package:syriapharmacy/common/basewidget/not_logged_in_bottom_sheet_widget.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_cart_mapping.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_commerce_api.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/features/cart/controllers/cart_controller.dart';
import 'package:syriapharmacy/features/product_details/widgets/cart_bottom_sheet_widget.dart';
import 'package:syriapharmacy/helper/price_converter.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/store_syria/widgets/store_syria_theme.dart';
import 'package:syriapharmacy/utill/custom_themes.dart';
import 'package:syriapharmacy/utill/dimensions.dart';

/// The add-to-cart sheet of a Store Syria shop: the state [CartBottomSheetWidget]
/// takes when that backend is selected. Options, prices and quantities are read
/// from the store when it opens.
class StoreSyriaProductSheetState extends State<CartBottomSheetWidget> {
  late Future<Map<String, dynamic>> _product = _load();
  int? _variantId;
  int _quantity = 1;
  bool _adding = false;

  Future<Map<String, dynamic>> _load() async {
    final answer =
        await StoreSyriaCommerceApi.instance.product(widget.product!.id!);
    if (!answer.ok) throw V1TransportException(answer.message);
    final product = (answer.data['product'] as Map).cast<String, dynamic>();
    final open = _variants(product).where((v) => v['sellable'] == true);
    if (open.length == 1) _variantId = open.single['id'] as int;
    return product;
  }

  static List<Map<String, dynamic>> _variants(Map<String, dynamic> product) =>
      product['variant_product'] == 1
          ? [
              for (final v in (product['variants'] as List? ?? const []))
                (v as Map).cast<String, dynamic>()
            ]
          : const [];

  Future<void> _add(Map<String, dynamic> product) async {
    if (!context.read<AuthController>().isLoggedIn()) {
      showModalBottomSheet(
          context: context,
          backgroundColor: Colors.transparent,
          builder: (_) => const NotLoggedInBottomSheetWidget());
      return;
    }
    setState(() => _adding = true);
    String? refusal;
    try {
      final answer = await StoreSyriaCommerceApi.instance.addToCart(
          productId: product['id'] as int,
          variantId: _variantId,
          quantity: _quantity);
      if (!answer.ok) refusal = answer.message;
    } on V1TransportException {
      refusal = Get.context!.mounted
          ? getTranslated('checkout_not_reached', Get.context!)
          : null;
    }
    if (!mounted) return;
    setState(() => _adding = false);
    if (refusal != null) {
      showCustomSnackBarWidget(refusal, context,
          snackBarType: SnackBarType.error);
      return;
    }
    context.read<CartController>().getCartData(context);
    Navigator.of(context).pop();
    showCustomSnackBarWidget(
        getTranslated('added_to_cart', Get.context!), Get.context!,
        snackBarType: SnackBarType.success);
  }

  @override
  Widget build(BuildContext context) => StoreSyriaTheme(builder: _sheet);

  Widget _sheet(BuildContext context) => Container(
        decoration: BoxDecoration(
          color: Theme.of(context).cardColor,
          borderRadius: const BorderRadius.vertical(top: Radius.circular(20)),
        ),
        constraints:
            BoxConstraints(maxHeight: MediaQuery.sizeOf(context).height * 0.85),
        child: SafeArea(
          minimum: const EdgeInsets.all(Dimensions.paddingSizeDefault),
          child: FutureBuilder<Map<String, dynamic>>(
            future: _product,
            builder: (context, loaded) =>
                loaded.connectionState != ConnectionState.done
                    ? const SizedBox(
                        height: 200,
                        child: Center(child: CircularProgressIndicator()))
                    : loaded.hasError
                        ? SizedBox(
                            height: 200,
                            child: Center(
                                child: TextButton.icon(
                                    onPressed: () =>
                                        setState(() => _product = _load()),
                                    icon: const Icon(Icons.refresh),
                                    label: Text(
                                        getTranslated('try_again', context)!))))
                        : _content(context, loaded.data!),
          ),
        ),
      );

  Widget _content(BuildContext context, Map<String, dynamic> product) {
    final variants = _variants(product);
    final chosen = variants.isEmpty
        ? product
        : variants.where((v) => v['id'] == _variantId).firstOrNull;
    final shown = chosen ?? product;
    final sellable = shown['sellable'] == true;
    final int? most = shown['available'] as int?;
    final price = storeSyriaMoney(shown['final_price']);
    final before = storeSyriaMoney(shown['price']);

    return Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            ClipRRect(
              borderRadius: BorderRadius.circular(12),
              child: CustomImageWidget(
                  image: '${product['cover_image_url'] ?? ''}',
                  width: 84,
                  height: 84,
                  fit: BoxFit.cover),
            ),
            const SizedBox(width: Dimensions.paddingSizeDefault),
            Expanded(
              child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('${product['name'] ?? ''}',
                        maxLines: 3,
                        overflow: TextOverflow.ellipsis,
                        style: textBold.copyWith(
                            fontSize: Dimensions.fontSizeLarge)),
                    const SizedBox(height: Dimensions.paddingSizeExtraSmall),
                    Wrap(
                        spacing: Dimensions.paddingSizeSmall,
                        crossAxisAlignment: WrapCrossAlignment.center,
                        children: [
                          Text(PriceConverter.convertPrice(context, price),
                              style: textBold.copyWith(
                                  color: Theme.of(context).colorScheme.primary,
                                  fontSize: Dimensions.fontSizeExtraLarge)),
                          if (before > price)
                            Text(PriceConverter.convertPrice(context, before),
                                style: textRegular.copyWith(
                                    color: Theme.of(context).hintColor,
                                    decoration: TextDecoration.lineThrough)),
                        ]),
                    if (!sellable)
                      Text(getTranslated('out_of_stock', context)!,
                          style: textMedium.copyWith(
                              color: Theme.of(context).colorScheme.error)),
                  ]),
            ),
            IconButton(
                tooltip: MaterialLocalizations.of(context).closeButtonTooltip,
                onPressed: () => Navigator.of(context).pop(),
                icon: const Icon(Icons.close)),
          ]),
          if (variants.isNotEmpty) ...[
            const SizedBox(height: Dimensions.paddingSizeDefault),
            Text(getTranslated('options', context)!, style: textBold),
            const SizedBox(height: Dimensions.paddingSizeSmall),
            Flexible(
              child: SingleChildScrollView(
                child: Wrap(
                    spacing: Dimensions.paddingSizeSmall,
                    runSpacing: Dimensions.paddingSizeExtraSmall,
                    children: [
                      for (final v in variants)
                        ChoiceChip(
                          key: ValueKey('variant-${v['id']}'),
                          label: Text('${v['variant'] ?? ''}'),
                          tooltip: v['sellable'] == true
                              ? null
                              : getTranslated('out_of_stock', context),
                          selected: v['id'] == _variantId,
                          onSelected: v['sellable'] == true
                              ? (_) => setState(() {
                                    _variantId = v['id'] as int;
                                    final limit = v['available'] as int?;
                                    if (limit != null && _quantity > limit) {
                                      _quantity = limit;
                                    }
                                  })
                              : null,
                        ),
                    ]),
              ),
            ),
          ],
          const SizedBox(height: Dimensions.paddingSizeDefault),
          Row(children: [
            Expanded(
                child: Text(getTranslated('quantity', context)!,
                    style: textMedium)),
            IconButton.outlined(
                key: const ValueKey('sheet-less'),
                onPressed:
                    _quantity > 1 ? () => setState(() => _quantity--) : null,
                icon: const Icon(Icons.remove)),
            SizedBox(
                width: 48,
                child: Text('$_quantity',
                    textAlign: TextAlign.center,
                    style:
                        textBold.copyWith(fontSize: Dimensions.fontSizeLarge))),
            IconButton.outlined(
                key: const ValueKey('sheet-more'),
                onPressed: sellable && (most == null || _quantity < most)
                    ? () => setState(() => _quantity++)
                    : null,
                icon: const Icon(Icons.add)),
          ]),
          const SizedBox(height: Dimensions.paddingSizeDefault),
          Row(children: [
            Expanded(
                child: Text(getTranslated('total_price', context)!,
                    style: textMedium)),
            Text(PriceConverter.convertPrice(context, price * _quantity),
                style: textBold.copyWith(fontSize: Dimensions.fontSizeLarge)),
          ]),
          const SizedBox(height: Dimensions.paddingSizeDefault),
          CustomButton(
            key: const ValueKey('sheet-add'),
            buttonText: getTranslated(
                !sellable
                    ? 'out_of_stock'
                    : chosen == null
                        ? 'choose_an_option'
                        : 'add_to_cart',
                context),
            isLoading: _adding,
            backgroundColor: sellable && chosen != null
                ? null
                : Theme.of(context).disabledColor,
            onTap: sellable && chosen != null && !_adding
                ? () => _add(product)
                : null,
          ),
        ]);
  }
}
