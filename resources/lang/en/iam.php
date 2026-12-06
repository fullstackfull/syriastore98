<?php

/*
|--------------------------------------------------------------------------
| `IAM-001` — the operator capability labels and descriptions.
|--------------------------------------------------------------------------
|
| Recovered decision text (plan section 06-G, the IAM table, row 1):
| «صلاحيات دقيقة لموظفي Super Admin.» — fine-grained permissions for Super
| Admin staff.
|
| A capability is a MACHINE NAME in `App\Support\Iam\OperatorCapabilities`,
| and its human label is the translation key `iam.capability.<name>`. That
| indirection is `config/kyc.php`'s own argument for `kyc.kind.<name>`:
| naming a capability commits the product to no English or Arabic wording, so
| the vocabulary and the words can be reviewed separately.
|
| THE NESTING IS LARAVEL'S DOT-SPLITTING AND NOT A CHOICE. `__()` parses a key
| into group and item and then `Arr::get()`s the item, so
| `iam.capability.platform.analytics` reads
| `['capability']['platform']['analytics']` out of this file. Every capability
| name begins `platform.`, so every label sits one level deeper than it looks.
|
| WHY BOTH FILES MUST MOVE TOGETHER. There is no humanising fallback here —
| `__()` returns the KEY when a line is missing — so a capability with no entry
| renders the literal `iam.capability.platform.analytics` on the screen, in both
| languages, at HTTP 200 with no error and no log line. That is the quietest
| failure in this feature, so `OperatorCapabilityVocabularyTest` asserts an
| entry in BOTH locales for every name in `OperatorCapabilities::ALL` and for
| every template, rather than trusting the convention.
|
| THE DESCRIPTIONS SAY WHAT THE CAPABILITY OPENS, NOT WHAT IT IS CALLED. An
| operator delegating access is deciding what somebody may see, and a label
| alone ("Platform configuration") does not answer that. Each description names
| the screens, because the alternative is an operator ticking a box to find out.
*/

return [

    'capability' => [
        'platform' => [
            'analytics' => 'Platform analytics',
            'revenue' => 'Platform revenue',
            'stores' => 'Merchant accounts and stores',
            'billing' => 'Plans and subscription billing',
            'verification' => 'Identity verification',
            'support_access' => 'Support access to merchant data',
            'approvals' => 'Approving dangerous actions',
            'operations' => 'Operations and incidents',
            'feature_control' => 'Feature control',
            'content' => 'Platform content',
            'integrations' => 'External integrations',
            'configuration' => 'Platform configuration',
            'staff' => 'Managing operator staff',
        ],
    ],

    'capability_description' => [
        'platform' => [
            'analytics' => 'Read platform-wide traffic and usage, export it, and read what the server reports about itself. Reading only.',
            'revenue' => 'Read what merchants pay Store Syria, and add to or take from a merchant\'s wallet balance. This capability moves money.',
            'stores' => 'Open Store 360 for any store, and create, disable or delete merchant accounts, their stores and their customers.',
            'billing' => 'Create and change subscription plans and their coupons, approve or reject bank-transfer receipts, refund a plan order, and disable or delete a plan.',
            'verification' => 'Open the identity verification queue, read uploaded identity and business documents, and approve or reject them. These documents are personal data.',
            'support_access' => 'Ask to reach a merchant\'s data, approve or refuse another operator\'s emergency request, end an access, and sign in as a merchant where a grant allows it.',
            'approvals' => 'Approve or reject a dangerous action another operator has asked for. Nobody can approve their own request.',
            'operations' => 'Read how the platform is running, record and update incidents, and publish a maintenance notice every merchant sees.',
            'feature_control' => 'Decide which features reach which stores, including switching one off for everybody.',
            'content' => 'Edit the platform\'s own public pages and release notes, and hand documentation review to somebody else.',
            'integrations' => 'Manage the chat integration links and their credentials, and read the external-shop diagnostics.',
            'configuration' => 'Change platform settings, the country, state and city lists every store picks an address from, the available languages, the email templates, and which add-ons are switched on.',
            'staff' => 'Create operator staff accounts and decide what each of them may do. This cannot be delegated: only an operator holding full platform access can do it.',
        ],
    ],

    /*
     | THE ROLE TEMPLATES. A template only ticks boxes on the form; nothing
     | stores which one was used, so these names carry no authority and the
     | operator may change any box before saving. Named after the desk rather
     | than after a job title, deliberately: a job title would be an org chart,
     | which `SUPPORT-005` records as the thing engineering must not invent.
     */
    'template' => [
        'support_agent' => 'Answers merchants',
        'finance_reviewer' => 'Answers money questions',
        'content_editor' => 'Publishes platform content',
        'platform_engineer' => 'Keeps the platform running',
    ],

];
