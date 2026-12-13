<!-- Account Sidebar -->
@if (isset($themeSettings['account_tab_status']) && $themeSettings['account_tab_status'] == '1')
<div class="lg:w-1/4">
    <div class="bg-gray-50 border md:p-6 p-4 rounded-lg shadow-sm">
        @if (isset($themeSettings['account_tab_customer_info']) && $themeSettings['account_tab_customer_info'] == '1')
        <div class="flex items-center gap-4 pb-4 border-b mb-4">
            <div
                class="bg-primary text-white h-12 w-12 rounded-full flex items-center justify-center flex-shrink-0">
                <i class="fas fa-user"></i>
            </div>
            <div>
                <h3 class="font-medium">{{ auth('customers')->user() ? auth('customers')->user()->first_name . ' ' . auth('customers')->user()->last_name : ''}}</h3>
                <p class="text-sm text-gray-500 break-all">{{ auth('customers')->user()->email ?? '' }}</p>
            </div>
        </div>
        @endif
        <ul class="space-y-1">
            @if (isset($themeSettings['account_tab_order_status']) && $themeSettings['account_tab_order_status'] == '1')
            <li>
                <a href="{{ route('order', $store->slug) }}"
                    class="block py-2 px-3 rounded-md hover:bg-primary/10 transition-all duration-300">
                    <div class="flex items-center gap-3">
                        <i class="fas fa-box text-gray-500"></i>
                        <span>{{ $themeSettings['account_tab_order_title'] ?? '' }}</span>
                    </div>
                </a>
            </li>
            @endif
            {{--
                P04-RET-03. THE ENTRANCE TO TWO SCREENS A SHOPPER COULD NOT REACH.

                `order.return.list` (returns and exchanges) and `reward.list` (reward-point
                history) are built, tenant-safe, customer-scoped and covered by tests, and both
                were referenced by NOTHING: measured across `resources/`, `themes/`, `public/` and
                `app/`, neither route name appeared anywhere, neither had a page route, and this
                sidebar offered Orders, Address, Wishlist, My Account, Support Ticket,
                Communication preferences and Logout. The directive's rule is that a controller, an
                endpoint or a backend alone is not a finished feature; this is the missing half.

                PLACED DIRECTLY AFTER ORDERS, because both lists are derived from orders and a
                shopper looking for a return looks where their orders are.

                NOT BEHIND A THEME SETTING, for the reason `Communication preferences` below
                records: every sibling above is gated on an `account_tab_<x>_status` flag with its
                label in `account_tab_<x>_title`, and a NEW flag is absent from every store created
                before this change, so it reads as off and the entry would still be unreachable for
                all of them -- the defect re-created by the mechanism meant to fix it. The labels
                are translated strings in both catalogues instead.

                SIGNED-IN ONLY, because both pages sit behind `EnsureCustomerAuthenticated`: a
                visitor clicking either would be bounced to the customer login. The same guard and
                the same reason as the two entries below.
            --}}
            @if (auth('customers')->user())
            <li>
                <a href="{{ route('returns', $store->slug) }}"
                    class="block py-2 px-3 rounded-md hover:bg-primary/10 transition-all duration-300">
                    <div class="flex items-center gap-3">
                        <i class="fas fa-undo text-gray-500"></i>
                        <span>{{ __('Returns and exchanges') }}</span>
                    </div>
                </a>
            </li>
            <li>
                <a href="{{ route('rewards', $store->slug) }}"
                    class="block py-2 px-3 rounded-md hover:bg-primary/10 transition-all duration-300">
                    <div class="flex items-center gap-3">
                        <i class="fas fa-gift text-gray-500"></i>
                        <span>{{ __('Rewards') }}</span>
                    </div>
                </a>
            </li>
            @endif
            @if (isset($themeSettings['account_tab_address_status']) && $themeSettings['account_tab_address_status'] == '1')
            <li>
                <a href="{{ route('address', $store->slug) }}"
                    class="block py-2 px-3 rounded-md hover:bg-primary/10 transition-all duration-300">
                    <div class="flex items-center gap-3">
                        <i class="fas fa-map-marker-alt text-gray-500"></i>
                        <span>{{ $themeSettings['account_tab_address_title'] ?? '' }}</span>
                    </div>
                </a>
            </li>
            @endif
            @if (isset($themeSettings['account_tab_wishlist_status']) && $themeSettings['account_tab_wishlist_status'] == '1')
            <li>
                <a href="{{ route('wishlist', $store->slug) }}"
                    class="block py-2 px-3 rounded-md hover:bg-primary/10 transition-all duration-300">
                    <div class="flex items-center gap-3">
                        <i class="fas fa-heart text-gray-500"></i>
                        <span>{{ $themeSettings['account_tab_wishlist_title'] ?? '' }}</span>
                    </div>
                </a>
            </li>
            @endif
            @if (isset($themeSettings['account_tab_detail_status']) && $themeSettings['account_tab_detail_status'] == '1')
            <li>
                <a href="{{ route('my-account.index', $store->slug) }}"
                    class="block py-2 px-3 rounded-md hover:bg-primary/10 transition-all duration-300">
                    <div class="flex items-center gap-3">
                        <i class="fas fa-user text-gray-500"></i>
                        <span>{{ $themeSettings['account_tab_detail_title'] ?? '' }}</span>
                    </div>
                </a>
            </li>
            @endif
            @if (isset($themeSettings['account_tab_support_ticket_status']) && $themeSettings['account_tab_support_ticket_status'] == '1')
            <li>
                <a href="{{ route('support.ticket', $store->slug) }}"
                    class="block py-2 px-3 rounded-md hover:bg-primary/10 transition-all duration-300">
                    <div class="flex items-center gap-3">
                        <i class="fas fa-ticket text-gray-500"></i>
                        <span>{{ $themeSettings['account_tab_support_ticket_title'] ?? '' }}</span>
                    </div>
                </a>
            </li>
            @endif
            {{--
                MKT-009(d). The only page a shopper can record a marketing GRANT on was linked
                from nowhere in the repository and was reachable only by typing its URL.

                NOT BEHIND A THEME SETTING, unlike every sibling above, and that is the decision.
                Those are gated on an `account_tab_<x>_status` flag with the label in
                `account_tab_<x>_title`; a new flag would be ABSENT from every store created
                before this change and would read as off, so the link would still be unreachable
                for all of them -- the defect re-created by the mechanism meant to fix it. The
                label is the same string the page's own title uses and is already translated.

                SIGNED-IN ONLY, because the route sits behind EnsureCustomerAuthenticated: a
                visitor clicking it would be sent to a login page instead. The logout control
                below reads the same guard for the same reason.
            --}}
            @if (auth('customers')->user())
            <li>
                <a href="{{ route('marketing.preferences.show', $store->slug) }}"
                    class="block py-2 px-3 rounded-md hover:bg-primary/10 transition-all duration-300">
                    <div class="flex items-center gap-3">
                        <i class="fas fa-bell text-gray-500"></i>
                        <span>{{ __('Communication preferences') }}</span>
                    </div>
                </a>
            </li>
            @endif
            {{--
                MKT-005 / GAP-191 -- THE MEMBERSHIP PAGE'S ENTRANCE, the same seam and the same shape
                as the preference-centre entry above it (one file for every theme: no theme overrides
                this partial, which is why that entry is here and not in four copies of the layout).

                SHOWN ONLY WHERE THE SHOP RUNS A PROGRAMME. `storeHasPublishedTiers()` is asked of the
                SIGNED-IN SHOPPER'S OWN store, never the slug, and a store that publishes no tier gets
                no link rather than a link to a page that can only say "there is no programme". It is
                NOT behind an `account_tab_<x>_status` theme flag, for the reason the entry above
                records: no store has such a row for a new item, so every existing store would read it
                as off and the link would be unreachable for all of them.
            --}}
            @if (auth('customers')->user()
                && \App\Support\Segments\ProgrammeTier::storeHasPublishedTiers((int) auth('customers')->user()->store_id))
            <li>
                <a href="{{ route('marketing.membership.show', $store->slug) }}"
                    class="block py-2 px-3 rounded-md hover:bg-primary/10 transition-all duration-300">
                    <div class="flex items-center gap-3">
                        <i class="fas fa-award text-gray-500"></i>
                        <span>{{ __('Your membership') }}</span>
                    </div>
                </a>
            </li>
            @endif
            @if (isset($themeSettings['account_tab_logout_status']) && $themeSettings['account_tab_logout_status'] == '1' && auth('customers')->user())
            <li>
                <form method="POST" action="{{ route('customer.logout',$slug) }}" id="form_logout">
                    @csrf
                    <a href="javascript::void(0);" onclick="event.preventDefault(); this.closest('form').submit();" class="block py-2 px-3 rounded-md hover:bg-primary/10 text-red-600 transition">
                        <div class="flex items-center gap-3">
                            <i class="fas fa-sign-out-alt"></i>
                            <span>{{ $themeSettings['account_tab_logout_title'] ?? '' }}</span>
                        </div>
                    </a>
                </form>
            </li>
            @endif
              @include('front_end.hooks.my_account_tab')
        </ul>
    </div>
</div>
@endif