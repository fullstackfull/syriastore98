import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:syriapharmacy/common/basewidget/custom_app_bar_widget.dart';
import 'package:syriapharmacy/common/basewidget/custom_button_widget.dart';
import 'package:syriapharmacy/common/basewidget/not_logged_in_bottom_sheet_widget.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_commerce_api.dart';
import 'package:syriapharmacy/features/address/controllers/address_controller.dart';
import 'package:syriapharmacy/features/address/domain/models/address_model.dart';
import 'package:syriapharmacy/features/cart/controllers/cart_controller.dart';
import 'package:syriapharmacy/features/checkout/widgets/order_place_bottomsheet_widget.dart';
import 'package:syriapharmacy/helper/price_converter.dart';
import 'package:syriapharmacy/helper/route_healper.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/store_syria/controllers/store_syria_checkout_controller.dart';
import 'package:syriapharmacy/store_syria/models/store_syria_quote.dart';
import 'package:syriapharmacy/store_syria/screens/store_syria_address_form_screen.dart';
import 'package:syriapharmacy/store_syria/widgets/store_syria_theme.dart';
import 'package:syriapharmacy/utill/custom_themes.dart';
import 'package:syriapharmacy/utill/dimensions.dart';

/// Checkout of a Store Syria shop: address, delivery method, coupon, note, and
/// the store's own figures. The order is paid in cash on delivery.
class StoreSyriaCheckoutScreen extends StatefulWidget {
  const StoreSyriaCheckoutScreen({super.key});

  @override
  State<StoreSyriaCheckoutScreen> createState() =>
      _StoreSyriaCheckoutScreenState();
}

class _StoreSyriaCheckoutScreenState extends State<StoreSyriaCheckoutScreen> {
  final _checkout =
      StoreSyriaCheckoutController(StoreSyriaCommerceApi.instance);
  final _coupon = TextEditingController();
  final _note = TextEditingController();
  List<AddressModel>? _addresses;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadAddresses());
  }

  @override
  void dispose() {
    _checkout.dispose();
    _coupon.dispose();
    _note.dispose();
    super.dispose();
  }

  /// Keeps the chosen address, else takes the default one, else the first.
  Future<void> _loadAddresses({int? prefer}) async {
    final found = await context.read<AddressController>().getAddressList();
    if (!mounted) return;
    final addresses = found ?? const <AddressModel>[];
    setState(() => _addresses = addresses);
    int? having(bool Function(AddressModel) test) =>
        addresses.where(test).firstOrNull?.id;
    await _checkout.chooseAddress(having((a) => a.id == prefer) ??
        having((a) => a.id == _checkout.addressId) ??
        having((a) => a.isBilling ?? false) ??
        addresses.firstOrNull?.id);
  }

  Future<void> _addAddress() async {
    final known = {...?_addresses?.map((a) => a.id)};
    await Navigator.of(context).push(MaterialPageRoute<void>(
        builder: (_) => const StoreSyriaAddressFormScreen()));
    if (!mounted) return;
    await _loadAddresses();
    final added = _addresses!.where((a) => !known.contains(a.id)).firstOrNull;
    if (added != null && added.id != _checkout.addressId) {
      await _checkout.chooseAddress(added.id);
    }
  }

  Future<void> _applyCoupon() async {
    if (_coupon.text.trim().isEmpty) return;
    FocusScope.of(context).unfocus();
    if (await _checkout.applyCoupon(_coupon.text)) _coupon.clear();
  }

  Future<void> _place() async {
    final order = await _checkout.place(_note.text);
    if (!mounted) return;
    if (order == null) {
      final why = _checkout.message;
      if (why != null && why.isNotEmpty) {
        showCustomSnackBarWidget(why, context,
            snackBarType: SnackBarType.error);
      }
      return;
    }
    context.read<CartController>().getCartData(context);
    RouterHelper.getOrderScreenRoute(
        isBackButtonExist: true,
        action: RouteAction.pushReplacement,
        fromPlaceOrder: true);
    WidgetsBinding.instance.addPostFrameCallback((_) => _showPlaced(order));
  }

  static void _showPlaced(String order) => showModalBottomSheet(
        context: Get.context!,
        isDismissible: false,
        enableDrag: false,
        isScrollControlled: true,
        backgroundColor: Colors.transparent,
        builder: (context) => Container(
          decoration: BoxDecoration(
            color: Theme.of(context).cardColor,
            borderRadius: const BorderRadius.vertical(top: Radius.circular(20)),
          ),
          child: OrderPlaceBottomSheetWidget(
            orderID: order,
            icon: Icons.check,
            title: getTranslated('order_placed', context),
            description: getTranslated('your_order_placed', context),
          ),
        ),
      );

  @override
  Widget build(BuildContext context) => StoreSyriaTheme(builder: _page);

  Widget _page(BuildContext context) => ListenableBuilder(
        listenable: _checkout,
        builder: (context, _) => Scaffold(
          appBar: CustomAppBar(title: getTranslated('checkout', context)),
          body: _addresses == null
              ? const Center(child: CircularProgressIndicator())
              : switch (_checkout.state) {
                  StoreSyriaCheckoutState.loading =>
                    const Center(child: CircularProgressIndicator()),
                  StoreSyriaCheckoutState.empty => _Notice(
                      icon: Icons.shopping_cart_outlined,
                      text: _checkout.message ?? '',
                      button: 'continue_shopping',
                      onTap: () => RouterHelper.getDashboardRoute(
                          action: RouteAction.pushReplacement, page: 'home')),
                  StoreSyriaCheckoutState.offline => _Notice(
                      icon: Icons.cloud_off_outlined,
                      text: _checkout.message ??
                          getTranslated('checkout_not_reached', context)!,
                      button: 'try_again',
                      onTap: _loadAddresses),
                  StoreSyriaCheckoutState.signedOut =>
                    const NotLoggedInBottomSheetWidget(
                        fromPage: RouterHelper.cartScreen),
                  StoreSyriaCheckoutState.ready =>
                    _body(context, _checkout.quote!),
                },
          bottomNavigationBar: _addresses != null &&
                  _checkout.state == StoreSyriaCheckoutState.ready
              ? _bottomBar(context, _checkout.quote!)
              : null,
        ),
      );

  Widget _body(BuildContext context, StoreSyriaQuote quote) => ListView(
        padding: const EdgeInsets.all(Dimensions.paddingSizeDefault),
        children: [
          _Section(
            title: 'delivery_address',
            action: 'add_new_address',
            onAction: _addAddress,
            children: [
              if (_addresses!.isEmpty)
                Text(getTranslated('checkout_needs_address', context)!,
                    style: textRegular),
              for (final address in _addresses!)
                _Option(
                  key: ValueKey('checkout-address-${address.id}'),
                  selected: address.id == _checkout.addressId,
                  title: [
                    address.contactPersonName,
                    if (address.addressType != null)
                      getTranslated(address.addressType, context),
                  ].nonNulls.where((v) => v.isNotEmpty).join(' · '),
                  subtitle: [
                    address.address,
                    address.city,
                    address.state,
                    address.country,
                    address.phone,
                  ].nonNulls.where((v) => v.isNotEmpty).join('، '),
                  onTap: () => _checkout.chooseAddress(address.id),
                ),
            ],
          ),
          if (quote.shippingRequired)
            _Section(title: 'shipping_method', children: [
              for (final method in quote.methods)
                _Option(
                  key: ValueKey('checkout-method-${method.id}'),
                  selected: method.id == quote.methodId,
                  title: method.title,
                  trailing: method.charge > 0
                      ? PriceConverter.convertPrice(context, method.charge)
                      : getTranslated('free', context),
                  onTap: () => _checkout.chooseMethod(method.id),
                ),
            ]),
          _Section(title: 'coupon_code', children: [
            if (_checkout.coupon != null && quote.couponAccepted)
              Row(children: [
                Icon(Icons.local_offer_outlined,
                    size: 20, color: Theme.of(context).colorScheme.primary),
                const SizedBox(width: Dimensions.paddingSizeSmall),
                Expanded(
                    child: Text(quote.couponCode ?? '', style: textMedium)),
                TextButton(
                    onPressed: _checkout.removeCoupon,
                    child: Text(getTranslated('remove', context)!)),
              ])
            else
              TextField(
                key: const ValueKey('checkout-coupon'),
                controller: _coupon,
                onSubmitted: (_) => _applyCoupon(),
                decoration: InputDecoration(
                  labelText: getTranslated('coupon_code', context),
                  errorText: _checkout.message,
                  errorMaxLines: 3,
                  border: OutlineInputBorder(
                      borderRadius: BorderRadius.circular(12)),
                  suffixIcon: TextButton(
                      key: const ValueKey('checkout-coupon-apply'),
                      onPressed: _checkout.refreshing ? null : _applyCoupon,
                      child: Text(getTranslated('apply', context)!)),
                ),
              ),
          ]),
          _Section(title: 'payment_method', children: [
            _Option(
              selected: quote.cashOnDelivery,
              title: getTranslated('cash_on_delivery', context)!,
              subtitle: quote.cashOnDelivery
                  ? null
                  : getTranslated('checkout_no_cash', context),
            ),
          ]),
          _Section(title: 'order_note', children: [
            TextField(
              key: const ValueKey('checkout-note'),
              controller: _note,
              minLines: 2,
              maxLines: 4,
              maxLength: 1000,
              decoration: InputDecoration(
                hintText: getTranslated('optional', context),
                border:
                    OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
              ),
            ),
          ]),
          _Section(title: 'checkout_figures', children: [
            _Figure('subtotal', quote.subtotal),
            if (quote.discount > 0) _Figure('discount', -quote.discount),
            if (quote.shippingRequired)
              quote.methodId == null
                  ? const _Figure('shipping_fee', null)
                  : _Figure('shipping_fee', quote.shipping),
            if (quote.tax > 0) _Figure('tax', quote.tax),
          ]),
        ],
      );

  Widget _bottomBar(BuildContext context, StoreSyriaQuote quote) => Material(
        color: Theme.of(context).cardColor,
        elevation: 8,
        child: SafeArea(
          minimum: const EdgeInsets.all(Dimensions.paddingSizeDefault),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Row(children: [
              Expanded(
                  child: Text(getTranslated('total', context)!,
                      style: textMedium.copyWith(
                          fontSize: Dimensions.fontSizeLarge))),
              if (_checkout.refreshing)
                const SizedBox.square(
                    dimension: 20,
                    child: CircularProgressIndicator(strokeWidth: 2))
              else
                Text(PriceConverter.convertPrice(context, quote.total),
                    key: const ValueKey('checkout-total'),
                    style: textBold.copyWith(
                        fontSize: Dimensions.fontSizeExtraLarge)),
            ]),
            const SizedBox(height: Dimensions.paddingSizeSmall),
            CustomButton(
              key: const ValueKey('checkout-place'),
              buttonText: getTranslated('proceed', context),
              isLoading: _checkout.placing,
              backgroundColor: _checkout.canPlace || _checkout.placing
                  ? null
                  : Theme.of(context).disabledColor,
              onTap: _checkout.canPlace ? _place : null,
            ),
          ]),
        ),
      );
}

class _Section extends StatelessWidget {
  const _Section(
      {required this.title,
      required this.children,
      this.action,
      this.onAction});
  final String title;
  final List<Widget> children;
  final String? action;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) => Container(
        margin: const EdgeInsets.only(bottom: Dimensions.paddingSizeDefault),
        padding: const EdgeInsets.all(Dimensions.paddingSizeDefault),
        decoration: BoxDecoration(
          color: Theme.of(context).cardColor,
          borderRadius: BorderRadius.circular(16),
          border: Border.all(
              color: Theme.of(context).primaryColor.withValues(alpha: .12)),
        ),
        child:
            Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Row(children: [
            Expanded(
                child: Text(getTranslated(title, context)!,
                    style:
                        textBold.copyWith(fontSize: Dimensions.fontSizeLarge))),
            if (action != null)
              TextButton.icon(
                  onPressed: onAction,
                  icon: const Icon(Icons.add, size: 18),
                  label: Text(getTranslated(action, context)!)),
          ]),
          const SizedBox(height: Dimensions.paddingSizeSmall),
          ...children,
        ]),
      );
}

class _Option extends StatelessWidget {
  const _Option(
      {super.key,
      required this.selected,
      required this.title,
      this.subtitle,
      this.trailing,
      this.onTap});
  final bool selected;
  final String title;
  final String? subtitle;
  final String? trailing;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final color = Theme.of(context).colorScheme.primary;
    return Semantics(
      inMutuallyExclusiveGroup: true,
      checked: selected,
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(12),
        child: ConstrainedBox(
          constraints: const BoxConstraints(minHeight: 48),
          child: Row(children: [
            Icon(
                selected
                    ? Icons.radio_button_checked
                    : Icons.radio_button_unchecked,
                color: selected ? color : Theme.of(context).hintColor),
            const SizedBox(width: Dimensions.paddingSizeSmall),
            Expanded(
              child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Text(title, style: textMedium),
                    if (subtitle?.isNotEmpty ?? false)
                      Text(subtitle!,
                          style: textRegular.copyWith(
                              fontSize: Dimensions.fontSizeSmall,
                              color: Theme.of(context).hintColor)),
                  ]),
            ),
            if (trailing != null) Text(trailing!, style: textBold),
          ]),
        ),
      ),
    );
  }
}

class _Figure extends StatelessWidget {
  const _Figure(this.name, this.amount);
  final String name;
  final double? amount;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 4),
        child: Row(children: [
          Expanded(
              child: Text(getTranslated(name, context)!, style: textRegular)),
          Text(
              amount == null
                  ? '—'
                  : '${amount! < 0 ? '- ' : ''}${PriceConverter.convertPrice(context, amount!.abs())}',
              key: ValueKey('checkout-$name'),
              style: textMedium),
        ]),
      );
}

class _Notice extends StatelessWidget {
  const _Notice(
      {required this.icon,
      required this.text,
      required this.button,
      required this.onTap});
  final IconData icon;
  final String text;
  final String button;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => Center(
        child: Padding(
          padding: const EdgeInsets.all(Dimensions.paddingSizeExtraLarge),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Icon(icon, size: 56, color: Theme.of(context).hintColor),
            const SizedBox(height: Dimensions.paddingSizeDefault),
            Text(text, textAlign: TextAlign.center, style: textMedium),
            const SizedBox(height: Dimensions.paddingSizeDefault),
            CustomButton(
                buttonText: getTranslated(button, context), onTap: onTap),
          ]),
        ),
      );
}
