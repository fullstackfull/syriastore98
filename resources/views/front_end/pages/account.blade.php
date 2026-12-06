@extends('front_end.layouts.app')

@section('page-title')
{{ __('Account Page') }}
@endsection

@section('content')
 {{-- GAP-095: this element was a nested main landmark. A document may hold only one, and the one that exists on EVERY storefront page -- and that the skip link targets -- is the layout's, so this one is a div. Nothing in any theme stylesheet or script selects the element: measured zero `main` selectors across all three. --}}
 <div class="ss-page">
    @if ($themeSettings['myaccount_status'] && $themeSettings['myaccount_status'] == '1')
    <!-- Common Banner Section -->
    <section class="banner-section relative lg:py-16 py-10 bg-cover bg-center" style="background-image: url('{{ get_file($themeSettings['myaccount_image'] ?? '') }}');">
      <div class="md:container w-full mx-auto px-4">
        <div class="text-center relative z-[2]">
          <h2 class="text-[26px] sm:text-4xl lg:text-5xl font-bold mb-4 capitalize">{{ $themeSettings['myaccount_title'] ?? __('My account') }}</h2>
        </div>
      </div>
    </section>
    @endif
    
    
    <section class="lg:py-20 py-10">
       <div class="md:container w-full mx-auto px-4">
           <div class="flex flex-col lg:flex-row lg:gap-8 gap-6">
               @include('front_end.common.account-tab')

               <!-- Main Content -->
               <div class="lg:w-3/4">
                   @if ($themeSettings['account_dashboard_status'] && $themeSettings['account_dashboard_status'] == '1')
                   <!-- Dashboard Section -->
                   <div id="dashboard" class="bg-gray-50 border md:p-6 p-4 rounded-lg shadow-sm mb-6">
                       <h2 class="font-heading font-bold text-xl md:text-2xl md:mb-6 mb-4">{{ $themeSettings['account_dashboard_title'] ?? '' }}</h2>

                        <div class="text-gray-600 md:mb-6 mb-4 flex flex-wrap items-center gap-1">
                            <span>{{ $themeSettings['account_dashboard_greeting'] ?? '' }}</span>
                            <span class="font-semibold">{{ $customer_name ?? '' }}</span>
                            <span>( {{ __('not') }}</span>
                            <span class="font-semibold">{{ $customer_name ?? '' }}</span>
                            <span>?</span>
                            <form method="POST" action="{{ route('customer.logout', $slug) }}" class="inline">@csrf
                                <a href="javascript:;" onclick="event.preventDefault(); this.closest('form').submit();" class="text-primary hover:underline">
                                    {{ __('Log out') }}
                                </a>
                            </form>
                            <span>)</span>
                        </div>

                       <p class="text-gray-600 mb-6">{!! $themeSettings['account_dashboard_description'] ?? '' !!}</p>

                       <!-- Dashboard Cards -->
                       <!-- Font Awesome CDN (add in <head> if not included already) -->
                       <link rel="stylesheet"
                           href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">

                       <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                            @if ($themeSettings['account_dashboard_order'] && $themeSettings['account_dashboard_order'] == '1')
                           <!-- Orders Card -->
                           <div
                               class="border rounded-lg p-4 flex flex-col items-center text-center hover:border-primary transition">
                               <div
                                   class="bg-primary md:h-12 md:w-12 h-10 w-10 rounded-full flex items-center justify-center mb-3">
                                   <i class="fas fa-box-open text-white"></i>
                               </div>
                               <h3 class="font-heading font-semibold mb-1">{{ $themeSettings['account_dashboard_order_title'] ?? '' }}</h3>
                               <p class="text-sm text-gray-500 mb-3">{{ $themeSettings['account_dashboard_order_desc'] ?? '' }}</p>
                               <a href="{{ route('order', $store->slug) }}" class="text-primary text-sm hover:underline mt-auto">{{ $themeSettings['account_dashboard_order_btn'] ?? '' }}</a>
                           </div>
                            @endif
                           @if ($themeSettings['account_dashboard_address'] && $themeSettings['account_dashboard_address'] == '1')
                           <!-- Addresses Card -->
                           <div
                               class="border rounded-lg p-4 flex flex-col items-center text-center hover:border-primary transition">
                               <div
                                   class="bg-primary md:h-12 md:w-12 h-10 w-10 rounded-full flex items-center justify-center mb-3">
                                   <i class="fas fa-map-marker-alt text-white"></i>
                               </div>
                               <h3 class="font-heading font-semibold mb-1">{{ $themeSettings['account_dashboard_address_title'] ?? '' }}</h3>
                               <p class="text-sm text-gray-500 mb-3">{{ $themeSettings['account_dashboard_address_desc'] ?? '' }}</p>
                               <a href="{{ route('address', $store->slug) }}" class="text-primary text-sm hover:underline mt-auto">{{ $themeSettings['account_dashboard_address_btn'] ?? '' }}</a>
                           </div>
                            @endif
                           @if ($themeSettings['account_dashboard_wishlist'] && $themeSettings['account_dashboard_wishlist'] == '1')
                           <!-- Wishlist Card -->
                           <div
                               class="border rounded-lg p-4 flex flex-col items-center text-center hover:border-primary transition">
                               <div
                                   class="bg-primary md:h-12 md:w-12 h-10 w-10 rounded-full flex items-center justify-center mb-3">
                                   <i class="fas fa-heart text-white"></i>
                               </div>
                               <h3 class="font-heading font-semibold mb-1">{{ $themeSettings['account_dashboard_wishlist_title'] ?? '' }}</h3>
                               <p class="text-sm text-gray-500 mb-3">{{ $themeSettings['account_dashboard_wishlist_desc'] ?? '' }}</p>
                               <a href="{{ route('wishlist', $store->slug) }}" class="text-primary text-sm hover:underline mt-auto">{{ $themeSettings['account_dashboard_wishlist_btn'] ?? '' }}</a>
                           </div>
                            @endif
                           @if ($themeSettings['account_dashboard_detail'] && $themeSettings['account_dashboard_detail'] == '1')
                           <!-- Account Card -->
                           <div
                               class="border rounded-lg p-4 flex flex-col items-center text-center hover:border-primary transition">
                               <div
                                   class="bg-primary md:h-12 md:w-12 h-10 w-10 rounded-full flex items-center justify-center mb-3">
                                   <i class="fas fa-user-circle text-white"></i>
                               </div>
                               <h3 class="font-heading font-semibold mb-1">{{ $themeSettings['account_dashboard_detail_title'] ?? '' }}</h3>
                               <p class="text-sm text-gray-500 mb-3">{{ $themeSettings['account_dashboard_detail_desc'] ?? '' }}</p>
                               <a href="{{ route('my-account.index', $store->slug) }}" class="text-primary text-sm hover:underline mt-auto">{{ $themeSettings['account_dashboard_detail_btn'] ?? '' }}</a>
                           </div>
                           @endif
                       </div>

                   </div>
                    @endif

                    {{--
                        MKT-005 -- THE SHOPPER'S OWN REFERRAL LINK AND WHAT IT HAS EARNED.

                        THE JOURNEY'S MISSING FIRST STEP. The referral money path has existed since
                        2026-12-02 and a shopper had no way to start it: their six-digit code lived
                        in a column and was printed on no screen in this application, so the only way
                        to refer anybody was to be told your own number by somebody with database
                        access.

                        SHOWN ONLY WHERE THE PROGRAMME CAN ACTUALLY PAY. `$referralCode` is null
                        unless the substrate exists AND the merchant has an enabled rule with a
                        positive percentage, so a store with no programme shows nothing rather than
                        inviting a shopper to work for no reward.

                        THE LINK IS NOT A THEME SETTING AND HAS NO `*_status` TOGGLE, unlike the
                        panels around it. That is deliberate: those toggles let a merchant hide a
                        panel, and hiding this one while the programme pays would leave a shopper
                        earning money they cannot see the source of. The programme's own rule is the
                        switch.
                    --}}
                    {{--
                        MKT-005 -- THE SHOPPER'S POINTS, WHAT THEY ARE WORTH, AND THE BUTTON THAT
                        SPENDS THEM.

                        SHOWN ONLY WHERE THE PROGRAMME PAYS. `rewardsAnything()` asks for the
                        toggle, an earn rate, a point value AND the one-authority substrate, so a
                        shop whose points are managed by the vendored add-on, or whose programme is
                        off, shows nothing rather than a balance nobody can spend.

                        THE HISTORY IS THE REQUIREMENT'S OWN WORDS -- «سجل حركات», a transaction
                        log. A balance with no history is a number a shopper cannot dispute, which
                        is why `LoyaltyLedger` records the balance before and after every movement.

                        THE BUTTON IS NOT THE CONTROL. `redeemLoyaltyPoints()` asks `quoteFor()`
                        again at write time, so a button rendered while the programme was live and
                        pressed after the merchant switched it off redeems nothing.
                    --}}
                    @if ($loyaltyProgramme->rewardsAnything())
                   <div class="bg-gray-50 border md:p-6 p-4 rounded-lg shadow-sm mb-6">
                       <h2 class="font-heading font-bold text-xl md:mb-6 mb-4">{{ __('Your points') }}</h2>

                       <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-4">
                           <div class="border rounded-lg p-4 text-center">
                               <p class="text-sm text-gray-500 mb-1">{{ __('Points you have') }}</p>
                               <p class="font-heading font-bold text-2xl">{{ number_format($loyaltyQuote['balance'], 2) }}</p>
                           </div>
                           <div class="border rounded-lg p-4 text-center">
                               <p class="text-sm text-gray-500 mb-1">{{ __('What they are worth') }}</p>
                               <p class="font-heading font-bold text-2xl">{{ currency_format_with_sym($loyaltyQuote['value'], $store->id) }}</p>
                           </div>
                       </div>

                       <p class="text-gray-600 mb-4">
                           {{ __('You earn :points points for every unit you spend, once your order is paid for.', ['points' => $loyaltyProgramme->pointsPerUnit]) }}
                       </p>

                       @if ($loyaltyQuote['can_redeem'])
                           <form method="POST" action="{{ route('loyalty.redeem', ['storeSlug' => $store->slug]) }}">
                               @csrf
                               <button type="submit" class="bg-primary text-white font-semibold px-5 py-2 rounded-lg">
                                   {{ __('Turn my points into a discount code') }}
                               </button>
                           </form>
                           <p class="text-sm text-gray-500 mt-2">
                               {{ __('You spend your whole balance at once and get one code to use at checkout. It is valid for :days days.', ['days' => $loyaltyProgramme->couponDays]) }}
                           </p>
                       @else
                           <p class="text-sm text-gray-500">
                               {{ __('You need :points points before you can turn them into a discount code.', ['points' => number_format($loyaltyQuote['min'])]) }}
                           </p>
                       @endif

                       @if ($loyaltyHistory !== [])
                           <h3 class="font-heading font-semibold text-base mt-6 mb-2">{{ __('Your points history') }}</h3>
                           <div class="overflow-x-auto">
                               <table class="w-full text-sm">
                                   <caption class="sr-only">{{ __('Your points history') }}</caption>
                                   <thead>
                                       <tr class="text-start text-gray-500">
                                           <th scope="col" class="py-2 pe-4 text-start">{{ __('What happened') }}</th>
                                           <th scope="col" class="py-2 pe-4 text-start">{{ __('Points') }}</th>
                                           <th scope="col" class="py-2 pe-4 text-start">{{ __('Balance after') }}</th>
                                           <th scope="col" class="py-2 text-start">{{ __('When') }}</th>
                                       </tr>
                                   </thead>
                                   <tbody>
                                       @foreach ($loyaltyHistory as $movement)
                                           <tr class="border-t">
                                               <td class="py-2 pe-4">
                                                   @if ($movement->kind === \App\Support\Loyalty\LoyaltyLedger::EARN)
                                                       {{ __('Earned on an order') }}
                                                   @elseif ($movement->kind === \App\Support\Loyalty\LoyaltyLedger::REDEEM)
                                                       {{ __('Turned into a discount code') }}
                                                   @elseif ($movement->kind === \App\Support\Loyalty\LoyaltyLedger::EXPIRE)
                                                       {{ __('Expired') }}
                                                   @elseif (\App\Support\Loyalty\LoyaltyProgramme::isExchangeReversal($movement->reason))
                                                       {{-- GAP-964: an exchange's settled refund difference, told apart from a
                                                            whole-order reversal by the marker the programme wrote. The reason
                                                            column itself is machine English and is never printed. --}}
                                                       {{ __('Adjusted for an exchange') }}
                                                   @else
                                                       {{ __('Taken back') }}
                                                   @endif
                                                   @if (! empty($movement->order_id))
                                                       <span class="text-gray-500">#{{ $movement->order_id }}</span>
                                                   @endif
                                               </td>
                                               <td class="py-2 pe-4">{{ number_format((float) $movement->points_delta, 2) }}</td>
                                               <td class="py-2 pe-4">
                                                   {{ $movement->balance_after === null ? '—' : number_format((float) $movement->balance_after, 2) }}
                                               </td>
                                               <td class="py-2">{{ \App\Models\Utility::dateFormat($movement->created_at) }}</td>
                                           </tr>
                                       @endforeach
                                   </tbody>
                               </table>
                           </div>
                       @endif

                       <p class="text-sm text-gray-500 mt-4">
                           {{ __('Points are taken back if an order is cancelled, returned, refunded, stops being paid for, or if part of it is exchanged for something cheaper. Points never expire.') }}
                       </p>
                   </div>
                    @endif

                    @if (! empty($referralCode))
                   <div class="bg-gray-50 border md:p-6 p-4 rounded-lg shadow-sm mb-6">
                       <h2 class="font-heading font-bold text-xl md:mb-6 mb-4">{{ __('Refer a friend') }}</h2>

                       <p class="text-gray-600 mb-4">
                           {{ __('Share this link. When somebody signs up through it and orders, you earn :percentage% of what they spend.', ['percentage' => $referralPercentage]) }}
                       </p>

                       <div class="flex flex-wrap items-center gap-2 mb-4">
                           <label for="referral-link" class="sr-only">{{ __('Your referral link') }}</label>
                           <input id="referral-link" type="text" readonly value="{{ $referralLink }}"
                                  class="flex-1 min-w-[260px] border rounded-lg px-3 py-2 text-sm bg-white"
                                  onclick="this.select();">
                           <span class="text-sm text-gray-500">{{ __('Your code') }}: <span class="font-semibold">{{ $referralCode }}</span></span>
                       </div>

                       <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                           <div class="border rounded-lg p-4 text-center">
                               <p class="text-sm text-gray-500 mb-1">{{ __('Friends who signed up') }}</p>
                               <p class="font-heading font-bold text-xl">{{ number_format($referralResults['signed_up']) }}</p>
                           </div>
                           <div class="border rounded-lg p-4 text-center">
                               <p class="text-sm text-gray-500 mb-1">{{ __('Orders you have earned on') }}</p>
                               <p class="font-heading font-bold text-xl">{{ number_format($referralResults['rewarded']) }}</p>
                           </div>
                           <div class="border rounded-lg p-4 text-center">
                               <p class="text-sm text-gray-500 mb-1">{{ __('Earned in total') }}</p>
                               <p class="font-heading font-bold text-xl">{{ currency_format_with_sym($referralResults['earned'], $store->id) }}</p>
                           </div>
                       </div>

                       <p class="text-sm text-gray-500 mt-4">
                           {{ __('Available to withdraw') }}:
                           <span class="font-semibold">{{ currency_format_with_sym($referralResults['balance'], $store->id) }}</span>.
                           {{ __('Your total earned does not go down when a withdrawal is paid out, so the two figures can differ.') }}
                       </p>

                       <p class="text-sm text-gray-500 mt-2">
                           {{ __('A reward is earned when your friend\'s order is paid for, and taken back if that order is cancelled or refunded. You cannot refer yourself.') }}
                       </p>
                   </div>
                    @endif

                    @if ($themeSettings['account_recent_order_status'] && $themeSettings['account_recent_order_status'] == '1')
                   <!-- Recent Orders -->
                   <div class="bg-gray-50 border md:p-6 p-4 rounded-lg shadow-sm mb-6">
                       <div class="flex items-center justify-between md:mb-6 mb-4 gap-4 flex-wrap">
                           <h2 class="font-heading font-bold text-xl">{{ $themeSettings['account_recent_order_title'] ?? '' }}</h2>
                           <a href="{{ route('order', $store->slug) }}" class="text-primary hover:underline text-sm">{{ $themeSettings['account_recent_order_view_all'] ?? '' }}</a>
                       </div>

                       <!-- Orders Table -->
                       <div class="overflow-x-auto">
                           <table class="md:w-full min-w-[570px]">
                               <thead class="ltr:text-left rtl:text-right bg-primary/10 border border-b">
                                   <tr>
                                       <th class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Order') }}</th>
                                       <th class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Date') }}</th>
                                       <th class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Status') }}</th>
                                       <th class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Total') }}</th>
                                       <th class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Actions') }}</th>
                                   </tr>
                               </thead>
                               <tbody class="divide-y">
                                @foreach ($recent_orders as $order)
                                   <tr>
                                       <td class="py-3 px-4 text-sm">{{ '#' .$order->product_order_id }}</td>
                                       <td class="py-3 px-4 text-sm">{{ \App\Models\Utility::dateFormat($order->order_date) }}</td>
                                       <td class="py-3 px-4">
                                           <span
                                               class="inline-block bg-green-100 text-green-600 px-2 py-1 rounded border border-green-600 text-xs font-medium">
                                               {{ getOrderStatusLabel($order->delivered_status)  }}
                                           </span>
                                       </td>
                                       <td class="py-3 px-4 text-sm font-medium">{{ currency_format_with_sym(($order->final_price ?? 0), $store->id) ?? SetNumberFormat($order->final_price) }}</td>
                                       <td class="py-3 px-4">
                                           <div class="flex gap-2">
                                               <a href="{{ route('order.details', [$store->slug, encrypt($order->id ?? '')]) }}"
                                                   class="text-primary hover:underline text-sm">{{ $themeSettings['account_recent_order_action'] ?? '' }}</a>
                                           </div>
                                       </td>
                                   </tr>
                                   @endforeach
                               </tbody>
                           </table>
                       </div>
                   </div>
                    @endif
                   @if ($themeSettings['account_detail_status'] && $themeSettings['account_detail_status'] == '1')
                   <!-- Account Details -->
                   <div id="account-details" class="bg-gray-50 border md:p-6 p-4 rounded-lg shadow-sm mb-6">
                       <h2 class="font-heading font-bold text-xl md:mb-6 mb-4">{{ $themeSettings['account_detail_title'] ?? '' }}</h2>

                       <form method="POST" action="{{ route('my-account.store', $store->slug) }}" >
                        @csrf
                        <input type="hidden" name="customer_id" value="{{ $customer->id ?? '' }}" />
                           <div class="grid grid-cols-1 md:grid-cols-2 md:gap-6 gap-4 md:mb-6 mb-4">
                               <div>
                                   <label for="first-name" class="block mb-2 font-medium md:text-base text-sm">{{ $themeSettings['account_detail_first_name'] ?? '' }} <span
                                           class="text-red-500">*</span></label>
                                   <input type="text" name="first_name" id="first-name" value="{{ $customer->first_name ?? 'John'}}" class="form-input ltr:text-left rtl:text-right" required />
                               </div>
                               <div>
                                   <label for="last-name" class="block mb-2 font-medium md:text-base text-sm">{{ $themeSettings['account_detail_last_name'] ?? '' }} <span
                                           class="text-red-500">*</span></label>
                                   <input type="text" name="last_name" id="last-name" value="{{ $customer->last_name ?? 'Doe' }}" class="form-input ltr:text-left rtl:text-right" required />
                               </div>
                               <div>
                                   <label for="email" class="block mb-2 font-medium md:text-base text-sm">{{ $themeSettings['account_detail_email'] ?? '' }} <span
                                           class="text-red-500">*</span></label>
                                   <input type="email" name="email" id="email" value="{{ $customer->email ?? 'john.doe@example.com' }}" class="form-input ltr:text-left rtl:text-right"
                                       required />
                               </div>
                               <div>
                                   <label for="phone" class="block mb-2 font-medium md:text-base text-sm">{{ $themeSettings['account_detail_phone'] ?? '' }}</label>
                                   <input type="tel" name="mobile" id="phone" value="{{ $customer->mobile ?? '(555) 123-4567' }}" class="form-input ltr:text-left rtl:text-right" />
                               </div>
                           </div>

                           <h3 class="font-heading font-semibold text-lg mb-4 border-b pb-2">{{ $themeSettings['account_detail_pwd_change'] ?? '' }}</h3>
                           <p class="text-sm text-gray-500 mb-4">{!! $themeSettings['account_detail_pwd_note'] ?? '' !!}</p>

                           <div class="grid grid-cols-1 md:grid-cols-2 md:gap-6 gap-4 md:mb-6 mb-4">
                               <div>
                                   <label for="current-password" class="block mb-2 font-medium md:text-base text-sm">{{ $themeSettings['account_detail_pwd_current'] ?? '' }}</label>
                                   <input type="password" name="old_password" id="current-password" class="form-input ltr:text-left rtl:text-right" />
                               </div>
                               <div>
                                   <label for="new-password" class="block mb-2 font-medium md:text-base text-sm">{{ $themeSettings['account_detail_pwd_new'] ?? '' }}</label>
                                   <input type="password" name="new_password" id="new-password" class="form-input ltr:text-left rtl:text-right" />
                               </div>
                               <div>
                                   <label for="confirm-password" class="block mb-2 font-medium md:text-base text-sm">{{ $themeSettings['account_detail_pwd_confirm'] ?? '' }}</label>
                                   <input type="password" name="new_password_confirmation" id="confirm-password" class="form-input ltr:text-left rtl:text-right" />
                               </div>
                           </div>

                           <div class="flex justify-start">
                               <button type="submit" class="btn-primary">
                                   {{ $themeSettings['account_detail_save'] ?? '' }}
                               </button>
                           </div>
                       </form>
                   </div>
                    @endif
                       @include('front_end.hooks.my_account_tab_form')
               </div>
           </div>
       </div>
   </section>
    
  </div>
@endsection