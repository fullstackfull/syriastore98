{{--
    P04-RET-03 -- THE SHOPPER'S REWARD-POINT HISTORY, PORTED TO THE STOREFRONT.

    THIS FRAGMENT WAS WRITTEN FOR A PARENT THAT DOES NOT EXIST ON THE STOREFRONT, and that is the
    finding rather than a tidy-up. Its markup was Bootstrap-era admin markup: `order-history-tbl`,
    `right-result-tbl`, `form-container`, `d-flex`, `align-items-center`, `justify-content-end`,
    `btn-secondary`, `continue-btn`. Measured: every one of those classes is defined in
    `public/css/custom.css` / `public/css/rtl-custom.css`, which are loaded by
    `resources/views/layouts/app.blade.php` and `layouts/guest.blade.php` -- the MERCHANT ADMIN
    layouts -- and by no storefront layout. All three themes load their own `main-style.css` plus
    the Tailwind runtime build, and none of them loads either admin sheet. So this screen's table
    and its two pagination buttons were styled by nothing at all here.

    It also called `get_reward(url)`, which is defined NOWHERE in the repository -- see
    `front_end/pages/partials/account-pagination.blade.php`, which records both that and the
    `currentPage() < 1` arithmetic that made Back dead regardless.

    The table below therefore follows the convention of the account screens that DO render:
    `front_end/pages/account.blade.php`'s recent-orders table -- an `overflow-x-auto` frame with a
    `min-w-[...]` table so a narrow phone scrolls the table instead of breaking the panel, a
    `ltr:text-left rtl:text-right` head so the heading row follows the document direction instead
    of a hardcoded side, and `divide-y` rows. Those utilities are in the fixed set that
    `public/css/storefront-appearance.css` re-points to design-system tokens under
    `[data-ss-theme="dark"]`, so dark mode is inherited rather than re-stated.

    `<caption class="sr-only">` gives the table an accessible name. The old markup had none, and a
    screen reader announced a three-column table with no indication of what it listed.
--}}
<div class="overflow-x-auto">
    <table class="order-history-tbl md:w-full min-w-[480px]">
        <caption class="sr-only">{{ __('Rewards') }}</caption>
        <thead class="ltr:text-left rtl:text-right bg-primary/10 border border-b">
            <tr>
                <th scope="col" class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Order ID') }}</th>
                <th scope="col" class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Order Date') }}</th>
                <th scope="col" class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Reward point') }}</th>
            </tr>
        </thead>
        <tbody class="divide-y">
            @if (count($orders) > 0)
                @foreach ($orders as $Order)
                    @php $order_data = $Order->order_detail($Order->id); @endphp
                    <tr>
                        <td class="py-3 px-4 text-sm">{{ $order_data['order_id'] }}</td>
                        <td class="py-3 px-4 text-sm text-gray-700">{{ $order_data['delivery_date'] }}</td>
                        <td class="py-3 px-4 text-sm font-medium">{{ $order_data['order_reward_point'] }}</td>
                    </tr>
                @endforeach
            @else
                <tr>
                    <td colspan="3" class="py-6 px-4 text-center text-gray-500">{{ __('No records found') }}</td>
                </tr>
            @endif
        </tbody>
    </table>
</div>
@include('front_end.pages.partials.account-pagination', ['paginator' => $orders ?? null])
