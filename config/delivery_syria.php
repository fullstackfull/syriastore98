<?php

return [

    /*
    |---------------------------------------------------------------------------
    | Delivery Syria — the base URL of the courier's parcel API
    |---------------------------------------------------------------------------
    |
    | `GAP-447`. Two first-party calls POST to the courier: parcel creation, which
    | carries the customer's name, phone, address and the order's value under the
    | merchant's own bearer token (`users.deliverysyria_secret`), and the parcel
    | list, which carries that token. Until 2026-12-06 both named
    | `https://jingle-name-buddhism.ngrok-free.dev` — a FREE `ngrok` tunnel
    | subdomain — directly in PHP, with no way to change it short of a code
    | change. An `ngrok-free.dev` name is ephemeral and re-registrable: whoever
    | holds it next receives every parcel push and every merchant token sent
    | after that moment.
    |
    | THIS SETTING DOES NOT CHANGE THE DESTINATION BY ITSELF, and that is
    | deliberate rather than timid. The repository's own code names the courier's
    | real host (`https://deliverysyria.com/api/secret/...`, in
    | `AccountProfileController` and `SettingController`), but it names it for a
    | DIFFERENT endpoint family, and the parcel paths
    | (`/api/parcel/create-with-security`, `/api/parcel/list-with-security`) are
    | known here only from the tunnel. Repointing them at a host this repository
    | has not seen serve them would be guessing a provider's API base — which
    | would either break every merchant's parcel push on deploy or send the same
    | customer data somewhere else entirely. So the seam is provided, the default
    | preserves today's behaviour exactly, and each use of that default is logged
    | as a warning naming the tunnel.
    |
    | TO FIX IT: set `DELIVERY_SYRIA_BASE_URL` to the courier's confirmed API
    | base (no trailing slash). The two call sites append the paths above. Once
    | that is confirmed it belongs here as the default, the fallback literal in
    | `PaymentService` and `DeliverySyriaController` goes, and
    | `OutboundDestinationSafeSetTest`'s declared EXCEPTION goes with it — that
    | test fails if the declaration outlives the defect, in either direction.
    |
    */

    'base_url' => env('DELIVERY_SYRIA_BASE_URL'),

];
