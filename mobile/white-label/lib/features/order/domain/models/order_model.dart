import 'package:syriapharmacy/data/model/image_full_url.dart';
import 'package:syriapharmacy/features/shop/domain/models/seller_model.dart';

class OrderModel {
  int? totalSize;
  String? limit;
  String? offset;
  List<Orders>? orders;

  OrderModel({this.totalSize, this.limit, this.offset, this.orders});

  OrderModel.fromJson(Map<String, dynamic> json) {
    totalSize = json['total_size'];
    limit = json['limit'];
    offset = json['offset'];
    if (json['orders'] != null) {
      orders = <Orders>[];
      json['orders'].forEach((v) {
        orders!.add(Orders.fromJson(v));
      });
    }
  }
}

class Orders {
  int? id;
  int? customerId;
  int? isGuest;
  String? customerType;
  String? paymentStatus;
  String? orderStatus;
  String? paymentMethod;
  String? transactionRef;
  String? paymentBy;
  String? paymentNote;
  double? orderAmount;
  double? paidAmount;
  double? adminCommission;
  String? cause;
  String? createdAt;
  String? updatedAt;
  double? discountAmount;
  String? discountType;
  String? couponCode;
  String? couponDiscountBearer;
  int? shippingMethodId;
  double? shippingCost;
  bool? isShippingFree;
  String? orderGroupId;
  String? verificationCode;
  bool? verificationStatus;
  int? sellerId;
  String? sellerIs;
  ShippingAddressData? shippingAddressData;
  int? deliveryManId;
  double? deliverymanCharge;
  String? expectedDeliveryDate;
  String? deliverymanAssignedAt;
  String? orderNote;
  int? billingAddress;
  BillingAddressData? billingAddressData;
  String? orderType;
  double? extraDiscount;
  String? extraDiscountType;
  String? freeDeliveryBearer;
  String? shippingType;
  String? deliveryType;
  String? deliveryServiceName;
  String? thirdPartyDeliveryTrackingId;
  int? orderDetailsCount;
  List<Details>? details;
  DeliveryMan? deliveryMan;
  Seller? seller;
  double? bringChangeAmount;
  String? bringChangeAmountCurrency;
  double? totalTaxAmount;
  String? taxModel;
  int? editedStatus;
  double? editDueAmount;
  double? editReturnAmount;

  /// The number the shop prints on the order, when it differs from [id].
  String? orderNumber;

  /// The backend's own payable total. When present the app shows it instead of
  /// adding the lines up again.
  double? serverTotal;

  /// What the shop's backend can do with this order. Absent means yes.
  bool canCancel = true;
  bool canReorder = true;
  bool hasInvoice = true;

  String get displayNumber => orderNumber ?? '$id';

  Orders(
      {this.id,
      this.customerId,
      this.isGuest,
      this.customerType,
      this.paymentStatus,
      this.orderStatus,
      this.paymentMethod,
      this.transactionRef,
      this.paymentBy,
      this.paymentNote,
      this.orderAmount,
      this.paidAmount,
      this.adminCommission,
      this.cause,
      this.createdAt,
      this.updatedAt,
      this.discountAmount,
      this.discountType,
      this.couponCode,
      this.couponDiscountBearer,
      this.shippingMethodId,
      this.shippingCost,
      this.isShippingFree,
      this.orderGroupId,
      this.verificationCode,
      this.verificationStatus,
      this.sellerId,
      this.sellerIs,
      this.shippingAddressData,
      this.deliveryManId,
      this.deliverymanCharge,
      this.expectedDeliveryDate,
      this.orderNote,
      this.billingAddress,
      this.billingAddressData,
      this.orderType,
      this.extraDiscount,
      this.extraDiscountType,
      this.freeDeliveryBearer,
      this.shippingType,
      this.deliveryType,
      this.deliveryServiceName,
      this.thirdPartyDeliveryTrackingId,
      this.orderDetailsCount,
      this.details,
      this.deliveryMan,
      this.seller,
      this.bringChangeAmount,
      this.bringChangeAmountCurrency,
      this.deliverymanAssignedAt,
      this.totalTaxAmount,
      this.taxModel,
      this.editedStatus,
      this.editDueAmount,
      this.editReturnAmount});

  Orders.fromJson(Map<String, dynamic> json) {
    id = json['id'];
    orderNumber = json['order_number']?.toString();
    serverTotal = double.tryParse('${json['server_total']}');
    canCancel = json['can_cancel'] != false;
    canReorder = json['can_reorder'] != false;
    hasInvoice = json['has_invoice'] != false;
    customerId = json['customer_id'];
    // The backend casts is_guest to bool; older payloads sent 0/1.
    final dynamic guestFlag = json['is_guest'];
    isGuest = switch (guestFlag) {
      bool value => value ? 1 : 0,
      num value => value.toInt(),
      String value => int.tryParse(value) ?? 0,
      _ => 0,
    };

    customerType = json['customer_type'];
    paymentStatus = json['payment_status'];
    orderStatus = json['order_status'];
    paymentMethod = json['payment_method'];
    transactionRef = json['transaction_ref'];
    paymentBy = json['payment_by'];
    paymentNote = json['payment_note'];
    orderAmount = json['order_amount'].toDouble();
    if (json['paid_amount'] != null) {
      paidAmount = json['paid_amount'].toDouble();
    } else {
      paidAmount = 0;
    }
    adminCommission = double.tryParse(json['admin_commission'].toString());
    cause = json['cause'];
    createdAt = json['created_at'];
    updatedAt = json['updated_at'];
    discountAmount = json['discount_amount'].toDouble();
    discountType = json['discount_type'];
    couponCode = json['coupon_code'];
    couponDiscountBearer = json['coupon_discount_bearer'];
    shippingMethodId = json['shipping_method_id'];
    shippingCost = json['shipping_cost'].toDouble();
    isShippingFree = json['is_shipping_free'] ?? false;
    orderGroupId = json['order_group_id'];
    verificationCode = json['verification_code'];
    verificationStatus = json['verification_status'] ?? false;
    sellerId = json['seller_id'];
    sellerIs = json['seller_is'];
    final shippingData = json['shipping_address_data'];
    shippingAddressData = shippingData is Map<String, dynamic>
        ? ShippingAddressData.fromJson(shippingData)
        : null;
    deliveryManId = json['delivery_man_id'];
    if (json['deliveryman_charge'] != null) {
      deliverymanCharge = double.parse(json['deliveryman_charge'].toString());
    } else {
      deliverymanCharge = 0;
    }

    expectedDeliveryDate = json['expected_delivery_date'];
    deliverymanAssignedAt = json['deliveryman_assigned_at'];
    orderNote = json['order_note'];
    billingAddress = json['billing_address'];
    billingAddressData = (json['billing_address_data'] != null &&
            json['billing_address_data'] is! List)
        ? BillingAddressData.fromJson(json['billing_address_data'])
        : null;
    orderType = json['order_type'];
    extraDiscount = json['extra_discount'].toDouble();
    extraDiscountType = json['extra_discount_type'];
    freeDeliveryBearer = json['free_delivery_bearer'];
    shippingType = json['shipping_type'];
    deliveryType = json['delivery_type'];
    deliveryServiceName = json['delivery_service_name'];
    thirdPartyDeliveryTrackingId = json['third_party_delivery_tracking_id'];
    if (json['order_details_count'] != null) {
      orderDetailsCount = int.parse(json['order_details_count'].toString());
    } else {
      orderDetailsCount = 0;
    }

    if (json['details'] != null) {
      details = <Details>[];
      json['details'].forEach((v) {
        details!.add(Details.fromJson(v));
      });
    }
    deliveryMan = json['delivery_man'] != null
        ? DeliveryMan.fromJson(json['delivery_man'])
        : null;
    seller = json['seller'] != null ? Seller.fromJson(json['seller']) : null;
    bringChangeAmount = double.tryParse('${json['bring_change_amount']}');
    bringChangeAmountCurrency = json['bring_change_amount_currency'];
    totalTaxAmount = json['total_tax_amount'] != null
        ? double.tryParse('${json['total_tax_amount']}')
        : null;
    taxModel = json['tax_model'];
    editedStatus = json['edited_status'];
    editDueAmount = json['edit_due_amount'] != null
        ? double.tryParse(json['edit_due_amount'].toString())
        : null;
    editReturnAmount = json['edit_return_amount'] != null
        ? double.tryParse(json['edit_return_amount'].toString())
        : null;
  }
}

class BillingAddressData {
  int? id;
  String? contactPersonName;
  String? addressType;
  String? address;
  String? city;
  String? zip;
  String? phone;
  String? createdAt;
  String? updatedAt;
  String? country;
  String? latitude;
  String? longitude;

  BillingAddressData(
      {this.id,
      this.contactPersonName,
      this.addressType,
      this.address,
      this.city,
      this.zip,
      this.phone,
      this.createdAt,
      this.updatedAt,
      this.country,
      this.latitude,
      this.longitude});

  BillingAddressData.fromJson(Map<String, dynamic> json) {
    id = json['id'];
    contactPersonName = json['contact_person_name'];
    addressType = json['address_type'];
    address = json['address'];
    city = json['city'];
    zip = json['zip'];
    phone = json['phone'];
    createdAt = json['created_at'];
    updatedAt = json['updated_at'];
    country = json['country'];
    latitude = json['latitude'];
    longitude = json['longitude'];
  }
}

class ShippingAddressData {
  int? _id;
  String? _contactPersonName;
  String? _addressType;
  String? _address;
  String? _city;
  String? _zip;
  String? _phone;
  String? _createdAt;
  String? _updatedAt;
  String? _country;

  ShippingAddressData(
      {int? id,
      String? contactPersonName,
      String? addressType,
      String? address,
      String? city,
      String? zip,
      String? phone,
      String? createdAt,
      String? updatedAt,
      void state,
      String? country}) {
    if (id != null) {
      _id = id;
    }

    if (contactPersonName != null) {
      _contactPersonName = contactPersonName;
    }
    if (addressType != null) {
      _addressType = addressType;
    }
    if (address != null) {
      _address = address;
    }
    if (city != null) {
      _city = city;
    }
    if (zip != null) {
      _zip = zip;
    }
    if (phone != null) {
      _phone = phone;
    }
    if (createdAt != null) {
      _createdAt = createdAt;
    }
    if (updatedAt != null) {
      _updatedAt = updatedAt;
    }

    if (country != null) {
      _country = country;
    }
  }

  int? get id => _id;
  String? get contactPersonName => _contactPersonName;
  String? get addressType => _addressType;
  String? get address => _address;
  String? get city => _city;
  String? get zip => _zip;
  String? get phone => _phone;
  String? get createdAt => _createdAt;
  String? get updatedAt => _updatedAt;
  String? get country => _country;

  ShippingAddressData.fromJson(Map<String, dynamic> json) {
    _id = json['id'];
    _contactPersonName = json['contact_person_name'];
    _addressType = json['address_type'];
    _address = json['address'];
    _city = json['city'];
    _zip = json['zip'];
    _phone = json['phone'];
    _createdAt = json['created_at'];
    _updatedAt = json['updated_at'];
    _country = json['country'];
  }
}

class DeliveryMan {
  int? _id;
  String? _fName;
  String? _lName;
  String? _phone;
  String? _countryCode;
  String? _email;
  String? _image;
  ImageFullUrl? _imageFullUrl;
  DeliveryMan(
      {int? id,
      String? fName,
      String? lName,
      String? phone,
      String? countryCode,
      String? email,
      String? image,
      ImageFullUrl? imageFullUrl}) {
    if (id != null) {
      _id = id;
    }
    if (fName != null) {
      _fName = fName;
    }
    if (lName != null) {
      _lName = lName;
    }
    if (phone != null) {
      _phone = phone;
    }

    if (countryCode != null) {
      _countryCode = countryCode;
    }

    if (email != null) {
      _email = email;
    }

    if (image != null) {
      _image = image;
    }
    if (imageFullUrl != null) {
      _imageFullUrl = imageFullUrl;
    }
  }

  int? get id => _id;
  String? get fName => _fName;
  String? get lName => _lName;
  String? get phone => _phone;
  String? get countryCode => _countryCode;
  String? get email => _email;
  String? get image => _image;
  ImageFullUrl? get imageFullUrl => _imageFullUrl;

  DeliveryMan.fromJson(Map<String, dynamic> json) {
    _id = json['id'];
    _fName = json['f_name'];
    _lName = json['l_name'];
    _phone = json['phone'];
    _countryCode = json['country_code'];
    _email = json['email'];
    _image = json['image'];
    _imageFullUrl = json['image_full_url'] != null
        ? ImageFullUrl.fromJson(json['image_full_url'])
        : null;
  }

  Map<String, dynamic> toJson() {
    final Map<String, dynamic> data = <String, dynamic>{};

    data['id'] = _id;
    data['f_name'] = _fName;
    data['l_name'] = _lName;
    data['phone'] = _phone;
    data['email'] = _email;
    data['image'] = _image;
    if (_imageFullUrl != null) {
      data['image_full_url'] = _imageFullUrl!.toJson();
    }
    return data;
  }
}

class Shop {
  String? image;
  String? name;
  Shop({this.image, this.name});

  Shop.fromJson(Map<String, dynamic> json) {
    image = json['image'];
    name = json['name'];
  }
}

class Details {
  Product? product;
  int? qty;
  double? price;
  double? tax;
  double? discount;

  Details({this.product, this.qty, this.price, this.tax, this.discount});

  Details.fromJson(Map<String, dynamic> json) {
    product =
        json['product'] != null ? Product.fromJson(json['product']) : null;
    qty = json['qty'];
    price = json['price'].toDouble();
    tax = json['tax'].toDouble();
    discount = json['discount'].toDouble();
  }
}

class Product {
  String? thumbnail;
  String? productType;
  ImageFullUrl? thumbnailFullUrl;

  Product({this.thumbnail, this.productType, this.thumbnailFullUrl});

  Product.fromJson(Map<String, dynamic> json) {
    thumbnail = json['thumbnail'];
    productType = json['product_type'];
    thumbnailFullUrl = json['thumbnail_full_url'] != null
        ? ImageFullUrl.fromJson(json['thumbnail_full_url'])
        : null;
  }
}
