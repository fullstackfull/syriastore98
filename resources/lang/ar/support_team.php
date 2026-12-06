<?php

/*
|--------------------------------------------------------------------------
| `SUPPORT-001` — أسماء طوابير فرق الدعم وما يشمله كل طابور.
|--------------------------------------------------------------------------
|
| THE ARABIC HALF OF `support_team.kind.*`, `support_team.kind_description.*`
| and the two `kind_fallback*` lines. `resources/lang/en/support_team.php`
| holds the reasoning in full; the two files must carry exactly the same
| keys, and `SupportSubjectKindVocabularyTest` asserts that for every kind in
| `SupportSubjectKinds::ROUTABLE`, in both directions.
|
| الترجمة مكتوبة على أعراف `resources/lang/ar.json` والمعجم الموجود. لم
| تُراجَع لغويًا من متحدث أصلي بعد؛ الاختبار يؤكد وجودها وأنها ليست المفتاح
| نفسه، لا أنها تُقرأ جيدًا.
*/

return [

    'kind' => [
        'order' => 'مشاكل الطلبات',
        'shopper' => 'أسئلة المشترين',
        'general' => 'كل ما تبقّى',
    ],

    'kind_description' => [
        'order' => 'التذاكر التي تذكر طلبًا — إرجاع، تأخّر توصيل، منتج خاطئ. تُفحص أولًا، فتذكرة مشترٍ عن طلب تصل إلى هنا لا إلى أسئلة المشترين.',
        'shopper' => 'التذاكر التي يفتحها مشترٍ ولا تتعلق بطلب معيّن — حساب، كلمة مرور، سؤال قبل الشراء.',
        'general' => 'التذاكر التي يفتحها فريقك، والتذاكر القديمة التي لا يمكن تحديد صاحبها من السجل.',
    ],

    'kind_fallback' => 'كل ما لم يُطالب به أعلاه',
    'kind_fallback_description' => 'اجعل هذا الفريق هو من يجيب أي تذكرة لم يطالب بها فريق آخر. فريق واحد فقط يمكن أن يكون كذلك، فاختياره هنا ينقله من الفريق الذي يحمله الآن.',

];
