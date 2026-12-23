import 'package:flutter/material.dart';
import 'package:syriapharmacy/core/config/merchant_presentation.dart';
import 'package:syriapharmacy/theme/custom_theme_colors.dart';

/// How to reach **this merchant**: the contact channels and social accounts of
/// its own runtime configuration (P3-1).
///
/// Only what the merchant filled in is drawn, in a fixed order, so a merchant
/// that configured nothing gets an empty space rather than dead rows — and no
/// channel of another merchant can appear, because only this merchant's
/// document is read.
class MerchantContactSheet extends StatelessWidget {
  const MerchantContactSheet({
    super.key,
    required this.presentation,
    this.onOpen,
    this.showContacts = true,
    this.showSocialLinks = true,
  });

  final MerchantPresentation presentation;

  /// Opens a contact or a link. Left null in tests and wherever the caller has
  /// no launcher; the rows are then shown without an action.
  final void Function(Uri uri)? onOpen;

  /// A caller that already draws the contact rows itself (the about page) asks
  /// for the social accounts only.
  final bool showContacts;
  final bool showSocialLinks;

  static const Map<MerchantContactKind, IconData> _icons =
      <MerchantContactKind, IconData>{
    MerchantContactKind.email: Icons.mail_outline,
    MerchantContactKind.phone: Icons.call_outlined,
    MerchantContactKind.whatsapp: Icons.chat_outlined,
    MerchantContactKind.address: Icons.place_outlined,
  };

  @override
  Widget build(BuildContext context) {
    final contacts = showContacts ? presentation.contacts : const [];
    final links = showSocialLinks ? presentation.socialLinks : const [];
    if (contacts.isEmpty && links.isEmpty) return const SizedBox.shrink();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        for (final contact in contacts)
          ListTile(
            leading: Icon(_icons[contact.kind], color: BrandColors.primary),
            title: Text(contact.value,
                style: TextStyle(color: BrandColors.ink), maxLines: 2),
            onTap: onOpen == null ? null : () => onOpen!(contact.uri),
          ),
        if (links.isNotEmpty)
          Padding(
            padding: const EdgeInsets.all(12),
            child: Wrap(
              spacing: 12,
              runSpacing: 8,
              children: <Widget>[
                for (final link in links)
                  ActionChip(
                    label: Text(link.network),
                    avatar: Icon(Icons.public, color: BrandColors.primary),
                    onPressed: onOpen == null ? null : () => onOpen!(link.url),
                  ),
              ],
            ),
          ),
      ],
    );
  }
}
