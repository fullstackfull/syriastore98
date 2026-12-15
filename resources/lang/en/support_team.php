<?php

/*
|--------------------------------------------------------------------------
| `SUPPORT-001` — the support-team queue names and what each one covers.
|--------------------------------------------------------------------------
|
| A subject kind is a MACHINE NAME in
| `App\Support\SupportDesk\SupportSubjectKinds`, and its human label is the
| translation key `support_team.kind.<name>`. That indirection is
| `config/kyc.php`'s own argument for `kyc.kind.<name>`: naming a queue
| commits the product to no English or Arabic wording, so the vocabulary and
| the words can be reviewed separately.
|
| THE DESCRIPTIONS SAY WHICH TICKETS LAND IN A QUEUE, NOT WHAT IT IS CALLED.
| A merchant ticking "order problems" is deciding what work a colleague will
| see tomorrow morning, and a label alone does not answer that. The routing
| rule reads two columns of the ticket row and nothing else — there is no
| category column on `support_tickets` — so each sentence names the fact that
| puts a ticket there.
|
| `__()` RETURNS THE KEY WHEN A LINE IS MISSING, so an absent entry renders
| the literal `support_team.kind.order` on the screen, in both languages, at
| HTTP 200 with no error and no log line. `SupportSubjectKindVocabularyTest`
| asserts an entry in BOTH locales for every kind and for the fallback.
*/

return [

    'kind' => [
        'order' => 'Order problems',
        'shopper' => 'Shopper questions',
        'general' => 'Everything else',
    ],

    'kind_description' => [
        'order' => 'Tickets that name an order — a refund, a late delivery, the wrong item. Checked first, so a shopper asking about an order lands here rather than in shopper questions.',
        'shopper' => 'Tickets raised by a shopper about no particular order — an account, a password, a question before buying.',
        'general' => 'Tickets raised by your own staff, and older tickets where the shopper cannot be identified from the record.',
    ],

    /*
     | THE FALLBACK IS NOT A QUEUE and its wording has to say so, because a
     | merchant sees it in the same list of tickboxes. It is the reserved
     | routing key `*`: the team that takes whatever no other team claimed.
     */
    'kind_fallback' => 'Anything not claimed above',
    'kind_fallback_description' => 'Make this the team that answers a ticket no other team has claimed. Only one team can be this, so ticking it here takes it away from whichever team has it now.',

];
