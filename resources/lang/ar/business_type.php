<?php

/*
|--------------------------------------------------------------------------
| أنواع النشاط وقوالب المنتجات وأسماء الخصائص — العربية
|--------------------------------------------------------------------------
|
| `PRD-002`. The English file carries the full argument; the two rules that
| matter here:
|
|   1. THIS IS A GROUP FILE, not the JSON catalogue. A dotted key is resolved
|      through `resources/lang/ar/business_type.php` and nowhere else.
|   2. A MISSING ENTRY RENDERS ENGLISH, silently. `humanisedOrTranslated()`
|      humanises the machine name, so a type with no Arabic string shows
|      *"Auto Parts"* on an Arabic product form with no error.
|
| **THE ARABIC IS WHAT A SHOPKEEPER WOULD CALL THE TRADE, NOT A TRANSLATION OF
| THE ENGLISH.** That is a deliberate editorial choice and it shows in the
| values themselves: «بقالة ومواد غذائية» is how the trade is named on a sign,
| «قطع تبديل سيارات» rather than a calque of *auto parts*, «مصاغ» for jewellery
| rather than «مجوهرات», «مكتبة وقرطاسية» for books and stationery, «عدّة» for a
| tool, and «شتول» beside «بذور» because a nursery sells both under those words.
| Where the shop word and the catalogue word differ, the shop word wins — a
| merchant chooses from this list once, and it should read like their own sign
| rather than like a form.
*/

return [

    /* ---------------------------------------------------------------- business types */
    'groceries' => 'بقالة ومواد غذائية',
    'clothing' => 'ألبسة ومنسوجات',
    'electronics' => 'إلكترونيات وموبايلات',
    'home_and_furniture' => 'أثاث ومفروشات',
    'beauty' => 'مستحضرات تجميل وعناية شخصية',
    'pharmacy' => 'صيدلية ومستلزمات طبية',
    'books_and_stationery' => 'مكتبة وقرطاسية',
    'toys' => 'ألعاب أطفال',
    'sports' => 'مستلزمات رياضية ورحلات',
    'jewellery' => 'مصاغ وإكسسوارات',
    'auto_parts' => 'قطع تبديل سيارات',
    'hardware' => 'أدوات ومواد بناء',
    'agriculture' => 'مستلزمات زراعية',
    'crafts' => 'صناعات يدوية وهدايا',
    'digital_goods' => 'منتجات وخدمات رقمية',
    'general' => 'متجر عام',

    'field' => [

        /* ------------------------------------------------------------------- templates */
        'packaged_food' => 'مواد غذائية معلّبة',
        'fresh_produce' => 'خضار وفواكه',
        'garment' => 'قطعة ملابس',
        'home_textile' => 'منسوجات منزلية',
        'mobile_device' => 'موبايل أو تابلت',
        'appliance' => 'جهاز كهربائي',
        'furniture' => 'قطعة أثاث',
        'kitchenware' => 'أدوات مطبخ وتقديم',
        'skincare' => 'عناية بالبشرة والشعر',
        'fragrance' => 'عطر',
        'medicine' => 'دواء',
        'medical_supply' => 'مستلزم طبي',
        'book' => 'كتاب',
        'stationery' => 'قرطاسية',
        'toy' => 'لعبة',
        'game' => 'لعبة لوحية أو تركيب',
        'equipment' => 'تجهيزات رياضية',
        'outdoor_gear' => 'تجهيزات تخييم ورحلات',
        'fine_jewellery' => 'ذهب أو فضة',
        'accessory' => 'إكسسوار',
        'spare_part' => 'قطعة تبديل',
        'car_care' => 'زيوت وعناية بالسيارة',
        'building_material' => 'مادة بناء',
        'tool' => 'عدّة',
        'seed_or_seedling' => 'بذور أو شتول',
        'input' => 'سماد أو مبيد',
        'handmade' => 'قطعة يدوية',
        'gift_set' => 'طقم هدية',
        'digital_download' => 'ملف أو ترخيص',
        'service' => 'خدمة',
        'anything' => 'أي منتج',

        /* ---------------------------------------------------------------------- fields */
        'brand' => 'العلامة التجارية',
        'model' => 'الطراز',
        'size' => 'المقاس',
        'colour' => 'اللون',
        'material' => 'المادة',
        'weight' => 'الوزن',
        'dimensions' => 'الأبعاد',
        'country_of_origin' => 'بلد المنشأ',
        'expiry_date' => 'تاريخ انتهاء الصلاحية',
        'storage_instructions' => 'طريقة التخزين',
        'ingredients' => 'المكوّنات',
        'net_quantity' => 'الكمية الصافية',
        'fabric' => 'نوع القماش',
        'fit' => 'القَصّة',
        'care_instructions' => 'تعليمات العناية والغسيل',
        'intended_wearer' => 'الفئة',
        'warranty_period' => 'مدة الضمان',
        'power_rating' => 'استهلاك الطاقة',
        'storage_capacity' => 'سعة التخزين',
        'screen_size' => 'قياس الشاشة',
        'connectivity' => 'طرق الاتصال',
        'assembly_required' => 'يحتاج تجميعاً',
        'room' => 'الغرفة',
        'skin_type' => 'نوع البشرة',
        'volume' => 'الحجم',
        'active_ingredient' => 'المادة الفعّالة',
        'prescription_required' => 'يحتاج وصفة طبية',
        'dosage_form' => 'الشكل الدوائي',
        'author' => 'المؤلف',
        'publisher' => 'الناشر',
        'language' => 'اللغة',
        'page_count' => 'عدد الصفحات',
        'age_range' => 'الفئة العمرية',
        'safety_certification' => 'شهادة السلامة',
        'batteries_needed' => 'يحتاج بطاريات',
        'sport' => 'الرياضة',
        'metal' => 'المعدن',
        'carat' => 'العيار',
        'stone' => 'الحجر',
        'weight_in_grams' => 'الوزن بالغرام',
        'vehicle_make' => 'ماركة السيارة',
        'vehicle_model' => 'طراز السيارة',
        'model_years' => 'سنوات الصنع التي تناسبها',
        'part_number' => 'رقم القطعة',
        'grade' => 'الدرجة',
        'coverage' => 'مساحة التغطية',
        'crop' => 'المحصول',
        'made_by' => 'اسم الصانع',
        'occasion' => 'المناسبة',
        'licence_type' => 'نوع الترخيص',
        'delivery_method' => 'طريقة التسليم',
        'duration' => 'المدة',
        'pack_size' => 'عدد الوحدات في العلبة',
        'voltage' => 'الفولتية',
        'finish' => 'التشطيب',
    ],

];
