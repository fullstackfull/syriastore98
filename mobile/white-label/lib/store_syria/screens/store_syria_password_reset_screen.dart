import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:syriapharmacy/common/basewidget/custom_app_bar_widget.dart';
import 'package:syriapharmacy/common/basewidget/custom_button_widget.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_commerce_api.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/helper/velidate_check.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/store_syria/widgets/store_syria_theme.dart';
import 'package:syriapharmacy/utill/custom_themes.dart';
import 'package:syriapharmacy/utill/dimensions.dart';

enum _Step { email, code, password }

/// A forgotten password at a Store Syria shop: the store e-mails a code, the
/// code proves the address, and the new password is set.
class StoreSyriaPasswordResetScreen extends StatefulWidget {
  const StoreSyriaPasswordResetScreen({super.key});

  @override
  State<StoreSyriaPasswordResetScreen> createState() =>
      _StoreSyriaPasswordResetScreenState();
}

class _StoreSyriaPasswordResetScreenState
    extends State<StoreSyriaPasswordResetScreen> {
  final _form = GlobalKey<FormState>();
  final _email = TextEditingController();
  final _code = TextEditingController();
  final _password = TextEditingController();
  final _again = TextEditingController();

  _Step _step = _Step.email;
  String _resetToken = '';
  bool _busy = false;
  bool _hidden = true;

  @override
  void dispose() {
    for (final field in [_email, _code, _password, _again]) {
      field.dispose();
    }
    super.dispose();
  }

  /// The store's answer when it says yes; otherwise its reason is shown.
  Future<V1Envelope?> _ask(Future<V1Envelope> Function() call) async {
    setState(() => _busy = true);
    V1Envelope? answer;
    try {
      answer = await call();
    } on V1TransportException {
      answer = null;
    }
    if (!mounted) return null;
    setState(() => _busy = false);
    final words = answer?.message ?? '';
    showCustomSnackBarWidget(
        words.isNotEmpty
            ? words
            : getTranslated('checkout_not_reached', context),
        context,
        snackBarType:
            answer?.ok ?? false ? SnackBarType.success : SnackBarType.error);
    return answer?.ok ?? false ? answer : null;
  }

  Future<void> _sendCode() async {
    final api = StoreSyriaCommerceApi.instance;
    if (await _ask(() => api.sendResetCode(_email.text.trim())) != null) {
      _code.clear();
      setState(() => _step = _Step.code);
    }
  }

  Future<void> _next() async {
    if (!_form.currentState!.validate()) return;
    FocusScope.of(context).unfocus();
    final api = StoreSyriaCommerceApi.instance;
    final email = _email.text.trim();
    switch (_step) {
      case _Step.email:
        await _sendCode();
      case _Step.code:
        final answer =
            await _ask(() => api.checkResetCode(email, _code.text.trim()));
        if (answer == null) return;
        _resetToken = '${answer.data['reset_token']}';
        setState(() => _step = _Step.password);
      case _Step.password:
        final answer = await _ask(() => api.resetPassword(
            email: email, resetToken: _resetToken, password: _password.text));
        if (answer != null && mounted) Navigator.of(context).pop();
    }
  }

  @override
  Widget build(BuildContext context) => StoreSyriaTheme(builder: _page);

  Widget _page(BuildContext context) => Scaffold(
        appBar: CustomAppBar(title: getTranslated('reset_password', context)),
        body: Form(
          key: _form,
          child: ListView(
            padding: const EdgeInsets.all(Dimensions.paddingSizeDefault),
            children: [
              Text(
                switch (_step) {
                  _Step.email => getTranslated('reset_code_intro', context)!,
                  _Step.code =>
                    '${getTranslated('reset_code_sent', context)}\n${_email.text.trim()}',
                  _Step.password =>
                    getTranslated('reset_choose_password', context)!,
                },
                style: textRegular.copyWith(height: 1.6),
              ),
              const SizedBox(height: Dimensions.paddingSizeLarge),
              ...switch (_step) {
                _Step.email => [
                    _field(_email, 'email',
                        type: TextInputType.emailAddress,
                        hint: AutofillHints.email,
                        check: ValidateCheck.validateEmail),
                  ],
                _Step.code => [
                    _field(_code, 'reset_code',
                        type: TextInputType.number,
                        hint: AutofillHints.oneTimeCode,
                        digits: true,
                        check: (v) => ValidateCheck.validateEmptyText(
                            v, 'this_field_is_required')),
                    Align(
                      alignment: AlignmentDirectional.centerStart,
                      child: TextButton(
                        onPressed: _busy ? null : _sendCode,
                        child:
                            Text(getTranslated('resend_code', context)!.trim()),
                      ),
                    ),
                  ],
                _Step.password => [
                    _field(_password, 'new_password',
                        hint: AutofillHints.newPassword,
                        secret: true,
                        check: (v) => ValidateCheck.validatePassword(
                            v, 'this_field_is_required')),
                    _field(_again, 'confirm_password',
                        hint: AutofillHints.newPassword,
                        secret: true,
                        check: (v) => ValidateCheck.validateConfirmPassword(
                            v, _password.text)),
                  ],
              },
            ],
          ),
        ),
        bottomNavigationBar: SafeArea(
          minimum: const EdgeInsets.all(Dimensions.paddingSizeDefault),
          child: CustomButton(
            buttonText: getTranslated(
                switch (_step) {
                  _Step.email => 'send_otp',
                  _Step.code => 'verify',
                  _Step.password => 'save',
                },
                context),
            isLoading: _busy,
            onTap: _busy ? null : _next,
          ),
        ),
      );

  Widget _field(
    TextEditingController controller,
    String key, {
    required String? Function(String?) check,
    TextInputType? type,
    String? hint,
    bool secret = false,
    bool digits = false,
  }) =>
      Padding(
        padding: const EdgeInsets.only(bottom: Dimensions.paddingSizeDefault),
        child: TextFormField(
          key: ValueKey('reset-$key'),
          controller: controller,
          keyboardType: type,
          obscureText: secret && _hidden,
          autofillHints: hint == null ? null : [hint],
          inputFormatters:
              digits ? [FilteringTextInputFormatter.digitsOnly] : null,
          validator: check,
          decoration: InputDecoration(
            labelText: getTranslated(key, context),
            border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
            suffixIcon: secret
                ? IconButton(
                    tooltip: getTranslated(
                        _hidden ? 'show_password' : 'hide_password', context),
                    icon: Icon(_hidden
                        ? Icons.visibility_outlined
                        : Icons.visibility_off_outlined),
                    onPressed: () => setState(() => _hidden = !_hidden),
                  )
                : null,
          ),
        ),
      );
}
