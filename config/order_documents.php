<?php

return [

    /*
    |---------------------------------------------------------------------------
    | THE EMAILED ORDER-DOCUMENT CREDENTIAL — `P01-LEDGER-ORD-09` / `P1-ORD-09`
    |---------------------------------------------------------------------------
    |
    | `App\Http\Middleware\OrderDocumentAccessGuard` refuses every anonymous
    | caller on the order and customer-payment document uris, because `APP_KEY`
    | is in this repository's git history and the `Crypt::encrypt` id in those
    | URLs is therefore forgeable by anyone holding a clone. The disclosed cost
    | was that a GUEST's emailed link stopped working: `orders.customer_id` is 0
    | on a guest order, so no signed-in principal owns it, and that regression
    | has been live on every guest order ever since.
    | `App\Services\Orders\OrderDocumentToken` restores the access with a
    | per-order expiring credential. These two keys are its policy.
    |
    | ------------------------------------------------------------------------
    | WHY THIS IS ITS OWN FILE AND NOT TWO MORE KEYS IN `config/commerce.php`
    | ------------------------------------------------------------------------
    |
    | That was the first attempt and a test refused it, correctly.
    | `SingleTaxApplicationTest::test_the_flags_cannot_be_moved_by_an_environment_variable`
    | asserts that `config/commerce.php` contains no `env(` AT ALL, because the
    | setting it holds governs what a shopper is charged and an environment
    | variable moves that "with no diff, no review and no owner decision".
    | A SIGNING SECRET IS THE EXACT OPPOSITE CASE: it must come from the
    | environment and must never sit in a committed file. The two rules are both
    | right and cannot share a file, so they do not. The guard is left exactly
    | as it is.
    |
    | ------------------------------------------------------------------------
    |
    | `days` — THE LIFETIME, DECIDED AT 30 DAYS on 2026-12-06 under the
    | directive that put this row's open decisions to engineering. The ledger
    | row recorded it as *"Owner decides the document-token lifetime"*. The
    | link is a receipt a buyer refers back to, and what bounds how long that
    | matters is the return and refund window, not the checkout: thirty days
    | covers an ordinary return window with room, and is short enough that an
    | old mailbox archive is not a permanent door into somebody's order. An
    | operator may change it without a release; a nonsense value falls back to
    | 30 rather than minting a credential that never expires.
    |
    | `secret` — THE SIGNING SECRET, AND THE ONE THING NOT TO "SIMPLIFY".
    | It must NOT be `APP_KEY`, nor anything derived from it — which includes
    | Laravel's own `URL::signedRoute`, `Crypt` and `encrypt()`, all of which
    | key on it. That key's publication is the whole premise of the defect being
    | repaired, so a credential signed with it would be forgeable from a clone
    | of this repository. Set `ORDER_DOCUMENT_TOKEN_KEY` on a real server. Left
    | empty, the platform generates 32 random bytes once and keeps them in a
    | `settings` row with a NULL `store_id`, so a fresh install works with no
    | operator step and every store's links verify under the same key.
    |
    */
    'days' => env('ORDER_DOCUMENT_TOKEN_DAYS', 30),
    'secret' => env('ORDER_DOCUMENT_TOKEN_KEY'),

];
