import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:syriapharmacy/common/basewidget/custom_app_bar_widget.dart';
import 'package:syriapharmacy/common/basewidget/custom_button_widget.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_commerce_api.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/features/address/controllers/address_controller.dart';
import 'package:syriapharmacy/features/address/domain/models/address_model.dart';
import 'package:syriapharmacy/features/profile/controllers/profile_contrroller.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/store_syria/widgets/store_syria_place_picker.dart';
import 'package:syriapharmacy/store_syria/widgets/store_syria_theme.dart';
import 'package:syriapharmacy/utill/custom_themes.dart';
import 'package:syriapharmacy/utill/dimensions.dart';

/// Adds or edits a delivery address of a Store Syria shop. Country, state and
/// city are chosen from the store's lists, because delivery methods and taxes
/// are matched on them.
class StoreSyriaAddressFormScreen extends StatefulWidget {
  const StoreSyriaAddressFormScreen({super.key, this.address});
  final AddressModel? address;

  @override
  State<StoreSyriaAddressFormScreen> createState() =>
      _StoreSyriaAddressFormScreenState();
}

class _StoreSyriaAddressFormScreenState
    extends State<StoreSyriaAddressFormScreen> {
  static const List<String> _labels = ['home', 'office', 'others'];

  final _form = GlobalKey<FormState>();
  late final _name =
      TextEditingController(text: widget.address?.contactPersonName);
  late final _phone = TextEditingController(text: widget.address?.phone);
  late final _street = TextEditingController(text: widget.address?.address);
  late final _postcode = TextEditingController(text: widget.address?.zip);

  late String _label = widget.address?.addressType ?? _labels.first;
  late StoreSyriaPlace? _country =
      _place(widget.address?.countryId, widget.address?.country);
  late StoreSyriaPlace? _state =
      _place(widget.address?.stateId, widget.address?.state);
  late StoreSyriaPlace? _city =
      _place(widget.address?.cityId, widget.address?.city);

  StoreSyriaCommerceApi get _api => StoreSyriaCommerceApi.instance;

  static StoreSyriaPlace? _place(int? id, String? name) =>
      id == null ? null : StoreSyriaPlace(id, name ?? '');

  @override
  void initState() {
    super.initState();
    if (widget.address == null) {
      final profile = context.read<ProfileController>().userInfoModel;
      _name.text = [profile?.fName, profile?.lName]
          .where((part) => part?.isNotEmpty ?? false)
          .join(' ');
      _phone.text = profile?.phone ?? '';
    }
  }

  @override
  void dispose() {
    _name.dispose();
    _phone.dispose();
    _street.dispose();
    _postcode.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    if (!_form.currentState!.validate()) return;
    final address = AddressModel(
      id: widget.address?.id,
      contactPersonName: _name.text.trim(),
      phone: _phone.text.trim(),
      addressType: _label,
      address: _street.text.trim(),
      zip: _postcode.text.trim(),
      country: _country!.name,
      state: _state!.name,
      city: _city!.name,
      countryId: _country!.id,
      stateId: _state!.id,
      cityId: _city!.id,
      isBilling: widget.address?.isBilling ?? false,
    );
    final controller = context.read<AddressController>();
    if (address.id != null) {
      // Closes this screen itself once the store has it.
      return controller.updateAddress(context,
          addressModel: address, addressId: address.id);
    }
    final answer = await controller.addAddress(address);
    if (answer.isSuccess && mounted) Navigator.of(context).pop(true);
  }

  @override
  Widget build(BuildContext context) => StoreSyriaTheme(builder: _page);

  Widget _page(BuildContext context) {
    final saving = context.watch<AddressController>().isLoading;
    return Scaffold(
      appBar: CustomAppBar(
          title: getTranslated(
              widget.address == null ? 'add_new_address' : 'update_address',
              context)),
      body: Form(
        key: _form,
        child: ListView(
          padding: const EdgeInsets.all(Dimensions.paddingSizeDefault),
          children: [
            _text(_name, 'full_name', hints: const [AutofillHints.name]),
            _text(_phone, 'phone_number',
                type: TextInputType.phone,
                hints: const [AutofillHints.telephoneNumber]),
            _choice('country', _country, 'countries', _api.countries, (place) {
              _country = place;
              _state = _city = null;
            }),
            _choice('state', _state, 'states',
                _country == null ? null : () => _api.states(_country!.id),
                (place) {
              _state = place;
              _city = null;
            }),
            _choice(
                'city',
                _city,
                'cities',
                _state == null ? null : () => _api.cities(_state!.id),
                (place) => _city = place),
            _text(_street, 'address',
                lines: 2, hints: const [AutofillHints.fullStreetAddress]),
            _text(_postcode, 'zip',
                type: TextInputType.number,
                // The store keeps the postcode as a number.
                formats: [
                  FilteringTextInputFormatter.digitsOnly,
                  LengthLimitingTextInputFormatter(9),
                ],
                hints: const [
                  AutofillHints.postalCode
                ]),
            const SizedBox(height: Dimensions.paddingSizeExtraSmall),
            Text(getTranslated('address_type', context)!, style: textMedium),
            const SizedBox(height: Dimensions.paddingSizeSmall),
            Wrap(spacing: Dimensions.paddingSizeSmall, children: [
              for (final label in {..._labels, _label})
                ChoiceChip(
                  label: Text(getTranslated(label, context)!),
                  selected: _label == label,
                  onSelected: (_) => setState(() => _label = label),
                ),
            ]),
          ],
        ),
      ),
      bottomNavigationBar: SafeArea(
        minimum: const EdgeInsets.all(Dimensions.paddingSizeDefault),
        child: CustomButton(
          buttonText: getTranslated('save', context),
          isLoading: saving,
          onTap: saving ? null : _save,
        ),
      ),
    );
  }

  Widget _text(TextEditingController controller, String key,
          {TextInputType? type,
          int lines = 1,
          List<String>? hints,
          List<TextInputFormatter>? formats}) =>
      Padding(
        padding: const EdgeInsets.only(bottom: Dimensions.paddingSizeDefault),
        child: TextFormField(
          key: ValueKey('address-$key'),
          controller: controller,
          keyboardType: type,
          minLines: 1,
          maxLines: lines,
          autofillHints: hints,
          inputFormatters: formats,
          textInputAction: TextInputAction.next,
          decoration: _decoration(key),
          validator: (value) => (value ?? '').trim().isEmpty ? _missing : null,
        ),
      );

  Widget _choice(
          String key,
          StoreSyriaPlace? chosen,
          String listKey,
          Future<V1Envelope> Function()? load,
          void Function(StoreSyriaPlace) onChosen) =>
      Padding(
        padding: const EdgeInsets.only(bottom: Dimensions.paddingSizeDefault),
        child: FormField<int>(
          // A new parent empties the field, and with it an old complaint.
          key: ValueKey('address-$key-${chosen?.id}-${load != null}'),
          initialValue: chosen?.id,
          validator: (value) => value == null ? _missing : null,
          builder: (field) => InkWell(
            key: ValueKey('address-$key'),
            borderRadius: BorderRadius.circular(12),
            onTap: load == null
                ? null
                : () async {
                    final place = await pickStoreSyriaPlace(context,
                        title: getTranslated(key, context)!,
                        listKey: listKey,
                        load: load);
                    if (place != null && mounted) {
                      setState(() => onChosen(place));
                    }
                  },
            child: InputDecorator(
              isEmpty: chosen == null,
              decoration: _decoration(key).copyWith(
                errorText: field.errorText,
                enabled: load != null,
                suffixIcon: const Icon(Icons.keyboard_arrow_down),
              ),
              child: chosen == null ? null : Text(chosen.name),
            ),
          ),
        ),
      );

  InputDecoration _decoration(String key) => InputDecoration(
        labelText: getTranslated(key, context),
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
      );

  String get _missing => getTranslated('this_field_is_required', context)!;
}
