import 'package:flutter/material.dart';
import 'package:syriapharmacy/common/basewidget/custom_asset_image_widget.dart';
import 'package:syriapharmacy/features/shop/domain/models/seller_model.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/helper/shop_helper.dart';
import 'package:syriapharmacy/helper/route_healper.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/localization/controllers/localization_controller.dart';
import 'package:syriapharmacy/theme/custom_theme_colors.dart';
import 'package:syriapharmacy/utill/custom_themes.dart';
import 'package:syriapharmacy/utill/dimensions.dart';
import 'package:syriapharmacy/common/basewidget/custom_image_widget.dart';
import 'package:syriapharmacy/utill/images.dart';
import 'package:intl/intl.dart';
import 'package:provider/provider.dart';

class SellerCard extends StatefulWidget {
  final Seller? sellerModel;
  final bool isHomePage;
  final int index;
  final int length;
  const SellerCard(
      {super.key,
      this.sellerModel,
      this.isHomePage = false,
      required this.index,
      required this.length});

  @override
  State<SellerCard> createState() => _SellerCardState();
}

class _SellerCardState extends State<SellerCard> {
  bool vacationIsOn = false;
  @override
  Widget build(BuildContext context) {
    var splashController =
        Provider.of<SplashController>(context, listen: false);

    vacationIsOn = ShopHelper.isVacationActive(
      context,
      startDate: widget.sellerModel?.shop?.vacationStartDate,
      endDate: widget.sellerModel?.shop?.vacationEndDate,
      vacationDurationType: widget.sellerModel?.shop?.vacationDurationType,
      vacationStatus: widget.sellerModel?.shop?.vacationStatus,
      isInHouseSeller: widget.sellerModel?.id == 0,
    );

    return InkWell(
        onTap: () {
          RouterHelper.getTopSellerRoute(
            action: RouteAction.push,
            slug: widget.sellerModel?.shop?.slug,
            sellerId: widget.sellerModel?.id,
            temporaryClose: widget.sellerModel?.shop?.temporaryClose,
            vacationStatus: widget.sellerModel?.shop?.vacationStatus ?? false,
            vacationEndDate: widget.sellerModel?.shop?.vacationEndDate,
            vacationStartDate: widget.sellerModel?.shop?.vacationStartDate,
            vacationDurationType:
                widget.sellerModel?.shop?.vacationDurationType,
            name: widget.sellerModel?.shop?.name,
            banner: widget.sellerModel?.shop?.bannerFullUrl?.path,
            image: widget.sellerModel?.shop?.imageFullUrl?.path,
            totalProduct: widget.sellerModel?.productCount,
            totalReview: widget.sellerModel?.ratingCount,
            rating: widget.sellerModel?.averageRating?.toString(),
          );
        },
        child: Padding(
          padding: widget.isHomePage
              ? EdgeInsets.only(
                  left: widget.index == 0
                      ? Dimensions.paddingSizeSmall
                      : Provider.of<LocalizationController>(context,
                                  listen: false)
                              .isLtr
                          ? Dimensions.paddingSizeSmall
                          : 0,
                  right: widget.index + 1 == widget.length
                      ? Dimensions.paddingSizeSmall
                      : (Provider.of<LocalizationController>(context,
                                      listen: false)
                                  .isLtr &&
                              widget.isHomePage)
                          ? 0
                          : Dimensions.paddingSizeSmall,
                  bottom: Dimensions.paddingSizeExtraSmall)
              : const EdgeInsets.fromLTRB(
                  Dimensions.paddingSizeSmall,
                  Dimensions.paddingSizeDefault,
                  Dimensions.paddingSizeSmall,
                  0),
          child: Container(
            clipBehavior: Clip.none,
            decoration: BoxDecoration(
                borderRadius: BorderRadius.circular(20),
                color: Theme.of(context).cardColor,
                border: Border.all(color: BrandColors.hairline),
                boxShadow: [
                  BoxShadow(
                    color: BrandColors.ink.withValues(alpha: 0.08),
                    blurRadius: 20,
                    offset: const Offset(0, 8),
                  ),
                ]),
            child: Stack(
              children: [
                Column(children: [
                  SizedBox(
                      height: widget.isHomePage ? 57 : 75,
                      width: double.infinity,
                      child: ClipRRect(
                          borderRadius: const BorderRadius.only(
                              topLeft: Radius.circular(20),
                              topRight: Radius.circular(20)),
                          child: CustomImageWidget(
                              image: widget.sellerModel?.id == 0
                                  ? splashController.configModel?.inHouseShop
                                          ?.bannerFullUrl?.path ??
                                      ''
                                  : widget.sellerModel!.shop!.bannerFullUrl
                                          ?.path ??
                                      ''))),
                  Row(children: [
                    const SizedBox(
                        width: Dimensions.iconSizeExtraLarge +
                            Dimensions.paddingSizeLarge +
                            Dimensions.paddingSizeSmall),
                    Expanded(
                        child: SizedBox(
                      height: 50,
                      child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          mainAxisAlignment: MainAxisAlignment.start,
                          mainAxisSize: MainAxisSize.max,
                          children: [
                            SizedBox(height: Dimensions.paddingSizeExtraSmall),
                            Row(children: [
                              Flexible(
                                child: Text(
                                  widget.sellerModel?.id == 0
                                      ? splashController
                                              .configModel?.inHouseShop?.name ??
                                          ''
                                      : widget.sellerModel?.shop?.name ?? '',
                                  maxLines: 1,
                                  overflow: TextOverflow.ellipsis,
                                  style: tajawalHeavy.copyWith(
                                      height: 1.15,
                                      fontSize: Dimensions.fontSizeDefault,
                                      color: Theme.of(context)
                                          .textTheme
                                          .bodyLarge
                                          ?.color),
                                ),
                              ),
                              // The platform vouches for its own store and no
                              // other: being approved to trade is not the same
                              // as being verified.
                              if (widget.sellerModel?.id == 0) ...[
                                const SizedBox(width: 4),
                                Icon(Icons.verified_rounded,
                                    size: 15, color: BrandColors.blue),
                              ],
                            ]),
                            Row(
                              mainAxisAlignment: MainAxisAlignment.start,
                              children: [
                                CustomAssetImageWidget(Images.shopLocationIcon,
                                    height: 12, width: 12),
                                SizedBox(
                                    width: Dimensions.paddingSizeExtraSmall),
                                Expanded(
                                  child: Text(
                                      "${widget.sellerModel?.shop?.address}",
                                      style: textRegular.copyWith(
                                          fontSize: Dimensions.fontSizeSmall,
                                          color: Theme.of(context)
                                              .textTheme
                                              .bodyLarge
                                              ?.color,
                                          overflow: TextOverflow.ellipsis)),
                                ),
                              ],
                            ),
                          ]),
                    )),
                  ]),
                  Padding(
                      padding: const EdgeInsets.only(
                          left: Dimensions.paddingSizeSmall,
                          right: Dimensions.paddingSizeSmall,
                          bottom: 0),
                      child: Row(children: [
                        if ((widget.sellerModel?.ratingCount ?? 0) > 0) ...[
                          Expanded(
                            child: Container(
                              padding: const EdgeInsets.all(
                                  Dimensions.paddingSizeExtraSmall),
                              decoration: BoxDecoration(
                                  color: Theme.of(context)
                                      .hintColor
                                      .withValues(alpha: .10),
                                  borderRadius: BorderRadius.circular(99)),
                              child: Center(
                                child: Row(
                                    mainAxisAlignment: MainAxisAlignment.center,
                                    children: [
                                      Icon(Icons.star_rate_rounded,
                                          color: BrandColors.star, size: 15),
                                      Text(
                                          "${widget.sellerModel?.averageRating?.toStringAsFixed(1)} ",
                                          style: textMedium.copyWith(
                                            fontSize:
                                                Dimensions.fontSizeDefault,
                                            color: Theme.of(context)
                                                .textTheme
                                                .bodyLarge
                                                ?.color,
                                          )),
                                      Text(
                                          " (${widget.sellerModel?.ratingCount ?? 0})",
                                          style: textRegular.copyWith(
                                            fontSize:
                                                Dimensions.fontSizeDefault,
                                            color: Theme.of(context).hintColor,
                                          )),
                                    ]),
                              ),
                            ),
                          ),
                          SizedBox(width: Dimensions.paddingSizeSmall),
                        ],
                        Expanded(
                            child: Container(
                                padding: const EdgeInsets.all(
                                    Dimensions.paddingSizeExtraSmall),
                                decoration: BoxDecoration(
                                    color: BrandColors.primary
                                        .withValues(alpha: .10),
                                    borderRadius: BorderRadius.circular(99)),
                                child: Row(
                                    mainAxisAlignment: MainAxisAlignment.center,
                                    children: [
                                      Text(
                                        NumberFormat.compact().format(
                                            widget.sellerModel?.productCount ??
                                                0),
                                        style: textBold.copyWith(
                                            fontSize:
                                                Dimensions.fontSizeDefault,
                                            color:
                                                Theme.of(context).primaryColor),
                                      ),
                                      const SizedBox(
                                          width:
                                              Dimensions.paddingSizeExtraSmall),
                                      Text(
                                          "${getTranslated('products', context)}",
                                          style: textMedium.copyWith(
                                              fontSize:
                                                  Dimensions.fontSizeSmall,
                                              color: Theme.of(context)
                                                  .textTheme
                                                  .bodyLarge
                                                  ?.color))
                                    ])))
                      ])),
                ]),
                Positioned(
                    top: widget.isHomePage ? (57 - 20) : (75 - 20),
                    left: 10,
                    child: Stack(children: [
                      Container(
                        width: 60,
                        height: 60,
                        decoration: BoxDecoration(
                            shape: BoxShape.circle,
                            color: Theme.of(context).highlightColor,
                            border: Border.all(color: Colors.white, width: 2),
                            boxShadow: [
                              BoxShadow(
                                  color: BrandColors.ink.withValues(alpha: .16),
                                  blurRadius: 14,
                                  offset: const Offset(0, 4))
                            ]),
                        child: ClipOval(
                          child: CustomImageWidget(
                            image: widget.sellerModel!.id == 0
                                ? splashController.configModel!.inHouseShop
                                        ?.imageFullUrl?.path ??
                                    ''
                                : '${widget.sellerModel!.shop?.imageFullUrl?.path}',
                            width: 60,
                            height: 60,
                          ),
                        ),
                      ),
                      if ((widget.sellerModel!.shop!.temporaryClose ?? false) ||
                          vacationIsOn)
                        Container(
                            width: 60,
                            height: 60,
                            decoration: BoxDecoration(
                              color: Colors.black.withValues(alpha: .5),
                              shape: BoxShape.circle,
                              // borderRadius: const BorderRadius.all(Radius.circular(Dimensions.paddingSizeSmall))
                            )),
                      (widget.sellerModel!.shop!.temporaryClose ?? false)
                          ? SizedBox(
                              width: 60,
                              height: 60,
                              child: Center(
                                  child: Text(
                                      getTranslated(
                                          'temporary_closed', context)!,
                                      textAlign: TextAlign.center,
                                      style: textRegular.copyWith(
                                        color: Colors.white,
                                        fontSize: Dimensions.fontSizeExtraSmall,
                                      ))),
                            )
                          : vacationIsOn == true
                              ? SizedBox(
                                  width: 60,
                                  height: 60,
                                  child: Center(
                                      child: Text(
                                          getTranslated(
                                              'close_for_now', context)!,
                                          textAlign: TextAlign.center,
                                          style: textRegular.copyWith(
                                            color: Colors.white,
                                            fontSize:
                                                Dimensions.fontSizeExtraSmall,
                                          ))),
                                )
                              : const SizedBox(),
                    ]))
              ],
            ),
          ),
        ));
  }
}
