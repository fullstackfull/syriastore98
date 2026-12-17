<?php

/*
|--------------------------------------------------------------------------
| GAP-1427 — the Arabic half of the install and update wizards.
|--------------------------------------------------------------------------
|
| THIS FILE WAS 13 KEYS AGAINST THE ENGLISH FILE'S 129, AND THE OTHER NINE
| `resources/lang/` FILES WERE COMPLETE, SO THE WHOLE DOT-NOTATION ARABIC GAP
| LIVED HERE. `GAP-642` asked which JSON keys are in NEITHER `en.json` nor
| `ar.json`; that question cannot see a key that IS declared in English and has
| no Arabic row, which is this one, so all three existing Arabic instruments
| read clean through it.
|
| It is not a one-time setup screen. `XSS::handle()` sends a `super admin` to
| `redirect()->route('LaravelUpdater::welcome')` whenever a migration is
| pending, so the UPDATE wizard is a reachable operator surface and an
| Arabic-speaking operator was reading English LTR copy at upgrade time.
|
| TWO ORPHANS WERE DELETED RATHER THAN TRANSLATED: `environment.title` and
| `environment.save` existed here and NOT in the English file -- rows from an
| older release of the installer package that nothing reads. They are why the
| 116-key total gap and the 118 missing keys differed by two.
|
| WHAT IS DELIBERATELY NOT TRANSLATED, because translating it would be a
| configuration defect rather than a localisation:
|
|   - `Laravel`, `Pusher`, `Redis`        brands. `GAP-642` found an existing
|                                        Arabic value that had transliterated
|                                        `Laravel`; surfacing a broken string
|                                        is not a fix.
|   - `.env`                             a filename, and it is the literal the
|                                        operator has to type or look for.
|   - mysql / sqlite / pgsql / sqlsrv    the VALUES written into `.env`.
|   - debug … emergency                  likewise: `LOG_LEVEL` values.
|   - True / False                        likewise: `APP_DEBUG` values.
|   - QA                                  an acronym whose value is `qa`.
|
| `Local`, `Development`, `Production` and `Other` ARE translated: measured in
| `environment-wizard.blade.php`, the `<option value="…">` carries the literal
| and these keys are the display label only.
|
| MARKUP IS PRESERVED EXACTLY: `<code>.env</code>` in two values, and the
| `&amp;` entity in `environment.wizard.form.app_tabs.broadcasting_title` and
| `final.migration`. An escaped entity rewritten as a bare `&` would print as
| markup on a page that echoes these unescaped.
|
| `updater.overview.message` is a `trans_choice` value. English needs two
| segments; ARABIC HAS SIX PLURAL CATEGORIES, and two segments put every count
| above two on `MessageSelector`'s plural-index fallback. It is written in the
| explicit-range shape the 25 piped keys in `ar.json` already use -- zero, dual,
| broken plural, accusative singular, genitive singular -- and the placeholder
| is `:number`, not `:count`, because that is what the view passes.
|
*/

return [

    /*
     *
     * Shared translations.
     *
     */
    'title' => 'مُثبِّت Laravel',
    'next' => 'الخطوة التالية',
    'back' => 'السابق',
    'finish' => 'تثبيت',
    'forms' => [
        'errorTitle' => 'حدثت الأخطاء التالية:',
    ],

    /*
     *
     * Home page translations.
     *
     */
    'welcome' => [
        'templateTitle' => 'أهلًا بك',
        'title'   => 'مُثبِّت Laravel',
        'message' => 'معالج تثبيت وإعداد ميسّر.',
        'next'    => 'فحص المتطلبات',
    ],

    /*
     *
     * Requirements page translations.
     *
     */
    'requirements' => [
        'templateTitle' => 'الخطوة ١ | متطلبات الخادم',
        'title' => 'متطلبات الخادم',
        'next'    => 'فحص الأذونات',
    ],

    /*
     *
     * Permissions page translations.
     *
     */
    'permissions' => [
        'templateTitle' => 'الخطوة ٢ | الأذونات',
        'title' => 'الأذونات',
        'next' => 'إعداد البيئة',
    ],

    /*
     *
     * Environment page translations.
     *
     */
    'environment' => [
        'menu' => [
            'templateTitle' => 'الخطوة ٣ | إعدادات البيئة',
            'title' => 'إعدادات البيئة',
            'desc' => 'رجاءً اختر الطريقة التي تريد بها إعداد ملف <code>.env</code> الخاص بالتطبيق.',
            'wizard-button' => 'إعداد عبر معالج النموذج',
            'classic-button' => 'محرِّر النص التقليدي',
        ],
        'wizard' => [
            'templateTitle' => 'الخطوة ٣ | إعدادات البيئة | المعالج الموجَّه',
            'title' => 'معالج <code>.env</code> الموجَّه',
            'tabs' => [
                'environment' => 'البيئة',
                'database' => 'قاعدة البيانات',
                'application' => 'التطبيق',
            ],
            'form' => [
                'name_required' => 'اسم البيئة مطلوب.',
                'app_name_label' => 'اسم التطبيق',
                'app_name_placeholder' => 'اسم التطبيق',
                'app_environment_label' => 'بيئة التطبيق',
                'app_environment_label_local' => 'محلية',
                'app_environment_label_developement' => 'تطوير',
                'app_environment_label_qa' => 'QA',
                'app_environment_label_production' => 'إنتاج',
                'app_environment_label_other' => 'أخرى',
                'app_environment_placeholder_other' => 'أدخل اسم بيئتك...',
                'app_debug_label' => 'تنقيح التطبيق',
                'app_debug_label_true' => 'True',
                'app_debug_label_false' => 'False',
                'app_log_level_label' => 'مستوى سجلّ التطبيق',
                'app_log_level_label_debug' => 'debug',
                'app_log_level_label_info' => 'info',
                'app_log_level_label_notice' => 'notice',
                'app_log_level_label_warning' => 'warning',
                'app_log_level_label_error' => 'error',
                'app_log_level_label_critical' => 'critical',
                'app_log_level_label_alert' => 'alert',
                'app_log_level_label_emergency' => 'emergency',
                'app_url_label' => 'رابط التطبيق',
                'app_url_placeholder' => 'رابط التطبيق',
                'db_connection_failed' => 'تعذّر الاتصال بقاعدة البيانات.',
                'db_connection_label' => 'اتصال قاعدة البيانات',
                'db_connection_label_mysql' => 'mysql',
                'db_connection_label_sqlite' => 'sqlite',
                'db_connection_label_pgsql' => 'pgsql',
                'db_connection_label_sqlsrv' => 'sqlsrv',
                'db_host_label' => 'مضيف قاعدة البيانات',
                'db_host_placeholder' => 'مضيف قاعدة البيانات',
                'db_port_label' => 'منفذ قاعدة البيانات',
                'db_port_placeholder' => 'منفذ قاعدة البيانات',
                'db_name_label' => 'اسم قاعدة البيانات',
                'db_name_placeholder' => 'اسم قاعدة البيانات',
                'db_username_label' => 'اسم مستخدم قاعدة البيانات',
                'db_username_placeholder' => 'اسم مستخدم قاعدة البيانات',
                'db_password_label' => 'كلمة مرور قاعدة البيانات',
                'db_password_placeholder' => 'كلمة مرور قاعدة البيانات',

                'app_tabs' => [
                    'more_info' => 'مزيد من المعلومات',
                    'broadcasting_title' => 'البثّ والتخزين المؤقّت والجلسات &amp; الطوابير',
                    'broadcasting_label' => 'مشغّل البثّ',
                    'broadcasting_placeholder' => 'مشغّل البثّ',
                    'cache_label' => 'مشغّل التخزين المؤقّت',
                    'cache_placeholder' => 'مشغّل التخزين المؤقّت',
                    'session_label' => 'مشغّل الجلسات',
                    'session_placeholder' => 'مشغّل الجلسات',
                    'queue_label' => 'مشغّل الطوابير',
                    'queue_placeholder' => 'مشغّل الطوابير',
                    'redis_label' => 'مشغّل Redis',
                    'redis_host' => 'مضيف Redis',
                    'redis_password' => 'كلمة مرور Redis',
                    'redis_port' => 'منفذ Redis',

                    'mail_label' => 'البريد',
                    'mail_driver_label' => 'مشغّل البريد',
                    'mail_driver_placeholder' => 'مشغّل البريد',
                    'mail_host_label' => 'مضيف البريد',
                    'mail_host_placeholder' => 'مضيف البريد',
                    'mail_port_label' => 'منفذ البريد',
                    'mail_port_placeholder' => 'منفذ البريد',
                    'mail_username_label' => 'اسم مستخدم البريد',
                    'mail_username_placeholder' => 'اسم مستخدم البريد',
                    'mail_password_label' => 'كلمة مرور البريد',
                    'mail_password_placeholder' => 'كلمة مرور البريد',
                    'mail_encryption_label' => 'تشفير البريد',
                    'mail_encryption_placeholder' => 'تشفير البريد',

                    'pusher_label' => 'Pusher',
                    'pusher_app_id_label' => 'معرّف تطبيق Pusher',
                    'pusher_app_id_palceholder' => 'معرّف تطبيق Pusher',
                    'pusher_app_key_label' => 'مفتاح تطبيق Pusher',
                    'pusher_app_key_palceholder' => 'مفتاح تطبيق Pusher',
                    'pusher_app_secret_label' => 'سرّ تطبيق Pusher',
                    'pusher_app_secret_palceholder' => 'سرّ تطبيق Pusher',
                ],
                'buttons' => [
                    'setup_database' => 'إعداد قاعدة البيانات',
                    'setup_application' => 'إعداد التطبيق',
                    'install' => 'تثبيت',
                ],
            ],
        ],
        'classic' => [
            'templateTitle' => 'الخطوة ٣ | إعدادات البيئة | المحرِّر التقليدي',
            'title' => 'محرِّر البيئة التقليدي',
            'save' => 'حفظ ملف .env',
            'back' => 'استخدام معالج النموذج',
            'install' => 'حفظ وتثبيت',
        ],
        'success' => 'تم حفظ إعدادات ملف .env الخاص بك.',
        'errors' => 'تعذّر حفظ ملف .env، رجاءً أنشئه يدويًا.',
    ],

    'install' => 'تثبيت',

    /*
     *
     * Installed Log translations.
     *
     */
    'installed' => [
        'success_log_message' => 'تم تثبيت مُثبِّت Laravel بنجاح في ',
    ],

    /*
     *
     * Final page translations.
     *
     */
    'final' => [
        'title' => 'اكتمل التثبيت',
        'templateTitle' => 'اكتمل التثبيت',
        'finished' => 'تم تثبيت التطبيق بنجاح.',
        'migration' => 'مُخرَجات طرفية الترحيل &amp; التهيئة:',
        'console' => 'مُخرَجات طرفية التطبيق:',
        'log' => 'مُدخَل سجلّ التثبيت:',
        'env' => 'ملف .env النهائي:',
        'exit' => 'اضغط هنا للخروج',
    ],

    /*
     *
     * Update specific translations
     *
     */
    'updater' => [
        /*
         *
         * Shared translations.
         *
         */
        'title' => 'مُحدِّث Laravel',

        /*
         *
         * Welcome page translations for update feature.
         *
         */
        'welcome' => [
            'title'   => 'أهلًا بك في المُحدِّث',
            'message' => 'أهلًا بك في معالج التحديث.',
        ],

        /*
         *
         * Welcome page translations for update feature.
         *
         */
        'overview' => [
            'title'   => 'نظرة عامة',
            'message' => '{0} لا توجد تحديثات.|{1} يوجد تحديث واحد.|{2} يوجد تحديثان.|[3,10] توجد :number تحديثات.|[11,99] يوجد :number تحديثًا.|[100,*] يوجد :number تحديث.',
            'install_updates' => 'تثبيت التحديثات',
        ],

        /*
         *
         * Final page translations.
         *
         */
        'final' => [
            'title' => 'انتهى',
            'finished' => 'تم تحديث قاعدة بيانات التطبيق بنجاح.',
            'exit' => 'اضغط هنا للخروج',
        ],

        'log' => [
            'success_message' => 'تم تحديث مُثبِّت Laravel بنجاح في ',
        ],
    ],
];
