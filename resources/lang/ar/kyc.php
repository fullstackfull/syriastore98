<?php

/*
|--------------------------------------------------------------------------
| KYC — تسميات أنواع الوثائق. `J31`، قرار المالك بتاريخ 2026-11-30.
|--------------------------------------------------------------------------
|
| THE ARABIC HALF OF `kyc.kind.*`. `resources/lang/en/kyc.php` holds the
| reasoning in full; the two files must carry exactly the same keys, and
| `KycDocumentKindsDecisionTest` asserts that for every configured kind in both
| locations.
|
| WHY A MISSING KEY HERE IS WORSE THAN A MISSING KEY THERE. The application's
| fallback locale is English, and `KycAuthority::kindLabel()` humanises what it
| cannot translate — so an Arabic-reading merchant with a key missing from this
| file reads `National id` inside a right-to-left line. The page is valid, the
| direction is right, the words are the wrong language, and nothing reports it.
|
| THE VOCABULARY IS THE MASTER PLAN'S OWN (section 06-C) where the plan has a
| term — `الوثائق الخاصة` for private documents — and otherwise the ordinary
| Syrian commercial term rather than a freshly invented one: `السجل التجاري`
| for the commercial register, `عقد التأسيس` for the founding instrument.
|
| WHAT THIS DOES NOT CLAIM: that the Arabic is the terminology the owner would
| choose. That is human review, named as such in the handover rather than
| implied by a green test.
|
*/

return [

    'kind' => [

        /* `individual` — توثيق Store Syria للشخص. */
        'national_id' => 'الهوية الشخصية',
        'passport' => 'جواز السفر',
        'selfie_with_id' => 'صورة شخصية مع الهوية',

        /* في الخليتين: إثبات العنوان، وهو ليس إثبات الهوية. */
        'proof_of_address' => 'إثبات العنوان',

        /* `company` — توثيق Store Syria للشركة المسجّلة. */
        'commercial_registration' => 'السجل التجاري',
        'articles_of_association' => 'عقد التأسيس',
        'authorised_signatory_id' => 'هوية المفوَّض بالتوقيع',
        'authorisation_letter' => 'كتاب التفويض',

    ],

    /*
    |----------------------------------------------------------------------
    | مفردات الحالة بلغة القارئ.
    |----------------------------------------------------------------------
    |
    | أضيفت في 2026-12-06. كانت شاشة المراجعة تطبع القيمة البرمجية كما هي، فيقرأ
    | المشغّل العربي كلمة `approved` في صفحة عربية.
    |
    | القائمتان مغلقتان بعكس أنواع الوثائق أعلاه، لذلك يمكن التحقق من اكتمالهما:
    | يتحقق `OperatorSeesTheVerifiedPopulationTest` من وجود ترجمة لكل حالة في اللغتين انطلاقًا من ثوابت
    | النموذجين لا من هذه القائمة.
    |
    */
    'status' => [

        /* `KycVerification` */
        'unsubmitted' => 'لم تُرسل',
        'submitted' => 'أُرسلت',
        'in_review' => 'قيد المراجعة',
        'approved' => 'موثّقة',
        'rejected' => 'مرفوضة',
        'expired' => 'منتهية الصلاحية',

        /* `KycDocument` تضيف هاتين. */
        'pending' => 'بانتظار المراجعة',
        'superseded' => 'استُبدلت بملف أحدث',

    ],

];
