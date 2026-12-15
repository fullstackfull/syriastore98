{{--
     MKT-005 / P05-11 — «سجل حركات», THE LOYALTY POINT HISTORY A MERCHANT CAN READ.
     ============================================================================================

     Included from `customer/view.blade.php` (customer.show), which is where a merchant already
     goes to answer a question about one customer.

     WHY A SEPARATE FILE AND NOT MARKUP IN THAT VIEW. Three ratchets read
     `customer/view.blade.php` as WHOLE-FILE text — `CustomerOrdersTableInDataTableScopeTest` looks
     for a `<table class="…dataTable…">` and for a `card-body table-border-style ss-dt-card-body`
     wrapper anywhere in it. A second table in that file could satisfy both regexes on its own,
     leaving the orders table free to drift out of the DataTable scope with the ratchet still green.
     CLAUDE.md records exactly that failure: *"an assertion over a whole 7,000-line stylesheet
     answers 'does this string exist anywhere', and a mutation dropping one component's 44px target
     survived because another component had the same rule."* Keeping this markup in its own file
     leaves those reads measuring the table they were written for.

     `.ss-table` AND NOT `.dataTable`, for the same reason and one more: `public/js/custom.js`
     builds a simpleDatatables instance on every `.dataTable` and paginates it to ten rows while
     discarding the handle, so a history table would silently show ten of N movements with nothing
     to say it was truncated. `.ss-table` carries the design system's own 38 rules, including the
     `[dir="rtl"]` undo of the vendored `text-transform: uppercase` that does nothing for Arabic.

     BIDI: `<bdi>` ON EVERY NUMERIC RUN, never `dir="ltr"` on a block. A signed figure is the worst
     case in the whole product for this — in an RTL paragraph an unisolated `-490` can render with
     the minus at the wrong end, which for a points movement inverts its meaning. `customer/
     grid.blade.php` records why the attribute form is wrong: it flips the block's inherited
     `text-align: start`, so one cell right-aligns and its neighbour left-aligns.

     EVERY STRING GOES THROUGH `__()` AND HAS AN ARABIC ENTRY, pinned by
     `LoyaltyStringsAreTranslatedTest`. A missing entry returns the ENGLISH string, so the Arabic
     page renders perfectly, in the right direction, with English words in it — HTTP 200 and no log
     line. Only a census of the keys catches that.

     THE KIND IS TRANSLATED FROM THE STORED MACHINE NAME, never stored as a sentence: a stored
     English sentence cannot be translated after the fact.
--}}

@php
    /*
     * `$loyalty` is built by `CustomerController::show()`. Read defensively: this partial is
     * included from a view that other code may render, and a missing key must not 500 a screen a
     * merchant reaches with `Show Customer`.
     */
    $ssLoyaltyAvailable = (bool) ($loyalty['available'] ?? false);
    $ssLoyaltyBalance = $loyalty['balance'] ?? null;
    $ssLoyaltyHistory = $loyalty['history'] ?? collect();
    $ssLoyaltyVerdict = $loyalty['verdict'] ?? null;

    /*
     * `GAP-965`. WHICH PROGRAMME THE FIGURES BELONG TO. `programme` is the first-party ledger,
     * `vendored` the `RewardClubPoint` column, `none` neither -- and the three are a statement
     * each. The default is `vendored` rather than `programme`, because that is what every caller
     * of this partial meant before the key existed: a reader that defaulted the other way would
     * claim a derived balance for a column it had not read.
     */
    $ssLoyaltyAuthority = (string) ($loyalty['authority'] ?? ($ssLoyaltyAvailable ? 'vendored' : 'none'));
    $ssLoyaltyWorth = $loyalty['worth'] ?? null;
    $ssLoyaltyRewarding = (bool) ($loyalty['rewarding'] ?? false);
    $ssLoyaltyStoreId = (int) ($loyalty['store_id'] ?? 0);
    $ssLoyaltyMayConfigure = (bool) ($loyalty['may_configure'] ?? false);

    $ssPointKindLabels = [
        'earn' => __('Earned'),
        'redeem' => __('Redeemed'),
        'expire' => __('Expired'),
        'adjust' => __('Adjustment'),
    ];

    $ssPointKindTones = [
        'earn' => 'success',
        'redeem' => 'info',
        'expire' => 'warning',
        'adjust' => 'neutral',
    ];

    /* A points figure is a count, not money: no currency symbol and no currency formatter. */
    $ssPoints = static fn ($value) => number_format((float) $value, 2);
    $ssSignedPoints = static fn ($value) => ((float) $value > 0 ? '+' : '') . number_format((float) $value, 2);
@endphp

<div class="row mt-4">
    <div class="col-md-12">
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0">{{ __('Loyalty points history') }}</h5>
            </div>
            <div class="card-body">

                @if (! $ssLoyaltyAvailable)
                    {{--
                         THE HONEST EMPTY STATE, and the reason this branch exists at all.
                         `customers.total_club_point` is declared by a VENDORED migration that only
                         runs when `RewardClubPoint` is installed, so on most environments there is
                         no balance and no movement. An empty table here would read as "this
                         customer has never earned a point", which is a different and false
                         statement. `GAP-191`.
                    --}}
                    <div class="alert alert-info mb-0" role="status">
                        {{ __('The loyalty points programme is not installed on this store, so there are no points and no history to show.') }}
                    </div>
                @else

                    <div class="d-flex flex-wrap align-items-center gap-4 mb-3">
                        <div>
                            <span class="d-block ss-muted">{{ __('Current points balance') }}</span>
                            <span class="d-block h4 mb-0">
                                @if ($ssLoyaltyBalance === null)
                                    {{ __('Not available') }}
                                @else
                                    <bdi>{{ $ssPoints($ssLoyaltyBalance) }}</bdi>
                                @endif
                            </span>
                        </div>

                        @if ($ssLoyaltyWorth !== null)
                            {{--
                                 WHAT THE BALANCE IS WORTH IN MONEY, which is the figure a merchant
                                 is actually asked about -- "how much is this customer holding?" --
                                 and the one neither side of the product showed. Only the
                                 first-party programme owns a point value, so the controller hands
                                 a null for the vendored module rather than this screen inventing
                                 one for it.
                            --}}
                            <div>
                                <span class="d-block ss-muted">{{ __('What the balance is worth') }}</span>
                                <span class="d-block h4 mb-0">
                                    <bdi>{{ currency_format_with_sym($ssLoyaltyWorth, $ssLoyaltyStoreId) }}</bdi>
                                </span>
                                <span class="d-block ss-muted">{{ __('In your shop currency.') }}</span>
                            </div>
                        @endif

                        @if ($ssLoyaltyVerdict !== null)
                            <div>
                                <span class="d-block ss-muted">{{ __('Reconciliation') }}</span>
                                <span class="d-block">
                                    @if ($ssLoyaltyVerdict->isFinding())
                                        <x-ss.status-badge tone="warning" :label="__('Needs review')" />
                                    @else
                                        <x-ss.status-badge tone="success" :label="__('Balance matches the history')" />
                                    @endif
                                </span>
                            </div>
                        @endif
                    </div>

                    @if ($ssLoyaltyVerdict !== null)
                        {{--
                             THE VERDICT IN WORDS. Six readings, and they are different facts — see
                             `LoyaltyReconciliation`'s docblock. "No history" is emphatically NOT a
                             finding: it is the ordinary state of every customer in a store that
                             installed the ledger today, and reporting it as a problem is how a
                             control gets switched off on its first day.
                        --}}
                        <p class="ss-muted">
                            @switch($ssLoyaltyVerdict->status)
                                @case('no_history')
                                    {{ __('This balance was earned before the points history began, so it cannot be checked against it. New movements will be recorded from now on.') }}
                                    @break
                                @case('reconciled')
                                    {{ __('Every recorded movement adds up to the balance above.') }}
                                    @break
                                @case('balance_drift')
                                    {{ __('The recorded movements add up to a different balance, so something changed these points without being recorded. The balance above is what the customer can spend; nothing here has been corrected.') }}
                                    @break
                                @case('chain_broken')
                                    {{ __('There is a gap in the recorded movements, so at least one change to these points was never recorded.') }}
                                    @break
                                @case('incomplete_history')
                                    {{ __('Part of this history could not be checked, so the total cannot be confirmed.') }}
                                    @break
                                @default
                                    {{ __('This history cannot be checked on this store.') }}
                            @endswitch

                            @if ($ssLoyaltyVerdict->expected !== null && $ssLoyaltyVerdict->isFinding())
                                <span class="d-block">
                                    {{ __('Recorded movements add up to') }}
                                    <bdi>{{ $ssPoints($ssLoyaltyVerdict->expected) }}</bdi>
                                </span>
                            @endif
                        </p>
                    @endif

                    @if ($ssLoyaltyAuthority === 'programme')
                        {{--
                             WHAT REPLACES THE RECONCILIATION, and it is a stronger statement than
                             the one it replaces. `LoyaltyProgramme::balanceFor()` sums this
                             source's own signed deltas, so the balance IS the log: it cannot drift
                             from it the way a stored column can. Saying so is the honest answer to
                             the question the vendored branch answers with a badge.
                        --}}
                        <p class="ss-muted">
                            {{ __('These points are the movements below added up, so the balance and the history cannot disagree.') }}

                            @if ($ssLoyaltyMayConfigure)
                                {{-- THE WAY OUT OF THE SCREEN, in whichever state the programme is
                                     in: a merchant reading one customer's points is one question
                                     away from the rule that produced them. Gated on the SAME
                                     predicate as the screen it points at, so the product never
                                     offers a door it will then refuse. --}}
                                <a href="{{ route('marketing.loyalty.index') }}">{{ __('Loyalty points settings') }}</a>
                            @endif
                        </p>

                        @if (! $ssLoyaltyRewarding)
                            {{--
                                 SWITCHED OFF IS A THIRD FACT, not "no points" and not "not
                                 installed". A merchant whose programme is off still has customers
                                 holding points they can spend, and the first question after
                                 reading this balance is why nothing new is being earned.
                            --}}
                            <div class="alert alert-warning" role="status">
                                {{ __('The loyalty points programme is switched off for this store, so no new points are being earned.') }}
                            </div>
                        @endif
                    @endif

                    @if ($ssLoyaltyHistory->isEmpty())
                        <x-ss.empty
                            icon="history"
                            :title="__('No points movements recorded yet')"
                            :body="__('Earning, redeeming and adjusting points will appear here as they happen.')" />
                    @else
                        <div class="table-responsive">
                            <table class="table ss-table">
                                <caption class="visually-hidden">
                                    {{ __('Every recorded movement of this customer\'s loyalty points, newest first') }}
                                </caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Date') }}</th>
                                        <th scope="col">{{ __('Movement') }}</th>
                                        <th scope="col" class="ss-table__num">{{ __('Change') }}</th>
                                        <th scope="col" class="ss-table__num">{{ __('Balance after') }}</th>
                                        <th scope="col">{{ __('Order') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($ssLoyaltyHistory as $ssMovement)
                                        <tr>
                                            <td>
                                                <bdi>{{ \App\Models\Utility::dateFormat($ssMovement->created_at) }}</bdi>
                                            </td>
                                            <td>
                                                <x-ss.status-badge
                                                    :tone="$ssPointKindTones[$ssMovement->kind] ?? 'neutral'"
                                                    :label="$ssPointKindLabels[$ssMovement->kind] ?? __('Adjustment')" />

                                                @if ($ssMovement->kind === 'adjust')
                                                    {{--
                                                         WHY THESE POINTS WENT. Every reversal in
                                                         this programme is an adjusting row with a
                                                         negative delta, so the badge above says
                                                         "Adjustment" for a refund, a cancellation,
                                                         a return and an exchange alike -- and
                                                         telling them apart is the whole question a
                                                         merchant opens this screen with.
                                                         `movementCause()` reads the stored machine
                                                         reason; the sentence is chosen here,
                                                         because a stored English sentence cannot
                                                         be translated after the fact.
                                                    --}}
                                                    @switch(\App\Support\Loyalty\LoyaltyProgramme::movementCause($ssMovement->reason))
                                                        @case(\App\Support\Loyalty\LoyaltyProgramme::CAUSE_EXCHANGE)
                                                            <span class="d-block ss-muted">{{ __('Adjusted for an exchange') }}</span>
                                                            @break
                                                        @case(\App\Support\Loyalty\LoyaltyProgramme::CAUSE_REFUNDED)
                                                            <span class="d-block ss-muted">{{ __('Taken back because this order was refunded') }}</span>
                                                            @break
                                                        @case(\App\Support\Loyalty\LoyaltyProgramme::CAUSE_CANCELLED)
                                                            <span class="d-block ss-muted">{{ __('Taken back because this order was cancelled') }}</span>
                                                            @break
                                                        @case(\App\Support\Loyalty\LoyaltyProgramme::CAUSE_RETURNED)
                                                            <span class="d-block ss-muted">{{ __('Taken back because this order was returned') }}</span>
                                                            @break
                                                        @case(\App\Support\Loyalty\LoyaltyProgramme::CAUSE_UNSETTLED)
                                                            <span class="d-block ss-muted">{{ __('Taken back because the payment is no longer settled') }}</span>
                                                            @break
                                                    @endswitch
                                                @endif

                                                @if ($ssMovement->redemption_claimed && $ssMovement->kind !== 'redeem')
                                                    {{--
                                                         THE CLAIM, SHOWN AS A CLAIM. The order asked
                                                         to spend points and the balance did not go
                                                         down overall — which happens when the award
                                                         for that same order was larger than the
                                                         balance spent. Saying so is the difference
                                                         between a log and a label.
                                                    --}}
                                                    <span class="d-block ss-muted">{{ __('A redemption was requested on this order') }}</span>
                                                @endif
                                            </td>
                                            <td class="ss-table__num ss-num">
                                                <bdi>{{ $ssSignedPoints($ssMovement->points_delta) }}</bdi>
                                            </td>
                                            <td class="ss-table__num ss-num">
                                                @if ($ssMovement->balance_after === null)
                                                    {{ __('Not available') }}
                                                @else
                                                    <bdi>{{ $ssPoints($ssMovement->balance_after) }}</bdi>
                                                @endif
                                            </td>
                                            <td>
                                                @if ($ssMovement->order_id)
                                                    <bdi>#{{ $ssMovement->order_id }}</bdi>
                                                @else
                                                    {{ __('Not recorded') }}
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <p class="ss-muted mt-3 mb-0">
                            {{ __('This history is a record only. Nothing on this page changes a customer\'s points balance.') }}
                        </p>
                    @endif

                @endif

            </div>
        </div>
    </div>
</div>
