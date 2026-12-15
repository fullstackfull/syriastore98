@extends('front_end.layouts.app')

@section('page-title')
{{ __('Returns and exchanges') }}
@endsection

@section('content')
{{--
    `P04-RET-03`. THE ENTRANCE TO A SCREEN THAT ALREADY EXISTED.

    `front_end/sections/order_return_list.blade.php` is rendered by
    `AccountProfileController::order_return_list()` under that handler's store AND customer
    predicates -- the customer one being the `P1-ORD-07` fix -- and until this page existed there
    was no way for a shopper to see it: the route answers JSON, nothing linked it, and the account
    sidebar had no Returns entry.

    `ss-page` AND A `div`, NOT A `main`: a document may hold only one main landmark and the
    storefront layout already provides it (and the skip link targets it), which GAP-095 records
    across every other storefront page. The structure below -- banner-less section, the shared
    account sidebar, a `lg:w-3/4` panel -- is `front_end/pages/order.blade.php`'s, so the account
    area reads as one area and the sidebar highlights nothing per-page that could drift.

    THE PANEL HEADING IS A REAL `h1`-LEVEL STATEMENT OF WHERE YOU ARE, not a theme setting. Every
    sibling account page titles its panel from `$themeSettings['..._title']`; this page does not,
    for the same reason its sidebar entry is not behind an `account_tab_*_status` flag -- a new
    theme-setting key is ABSENT for every store created before this change and reads as empty, so
    the page would be reachable with a blank heading on every existing store. The string is
    translated in both catalogues instead.
--}}
<div class="ss-page">
    <section class="lg:py-20 py-10">
        <div class="md:container w-full mx-auto px-4">
            <div class="flex flex-col lg:flex-row md:gap-8 gap-6">
                @include('front_end.common.account-tab')

                <!-- Main Content -->
                <div class="lg:w-3/4">
                    <div class="bg-gray-50 border md:p-6 p-4 rounded-lg shadow-sm">
                        <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
                            <h2 class="font-heading font-bold md:text-2xl text-xl" id="returns-heading">
                                {{ __('Returns and exchanges') }}
                            </h2>
                            <a href="{{ route('order', $store->slug) }}"
                                class="text-primary hover:underline text-sm font-medium">
                                {{ __('Order History') }}
                            </a>
                        </div>

                        {{-- Filled by the gated fragment route; see the script below. --}}
                        <div class="order_return_list" aria-busy="true" aria-labelledby="returns-heading"></div>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>
@endsection

@push('page-script')
    <script>
      {{--
          THE HOST SIDE OF THE PAGINATION CONTRACT, AND IT IS WHY THIS BLOCK EXISTS.

          The fragment paginates with anchors inside `.pagination` and NAMES NO FUNCTION -- its old
          controls called `get_order(url)`, which is defined nowhere in the repository, so they
          raised a ReferenceError. The interception below is the same three lines
          `front_end/pages/order.blade.php` already runs for `order.page.filter`, which is the one
          account fragment that was reachable, so this page adopts a pattern that is in production
          rather than inventing one.

          `.pagination a` is delegated from `document` because the anchors arrive with the
          fragment, after this handler is bound.
      --}}
      $(document).ready(function() {
          let urlParams = new URLSearchParams(window.location.search);
          order_return_list_load(urlParams.get('page') || 1);
      });

      $(document).on('click', '.order_return_list .pagination a', function(e) {
          e.preventDefault();
          let page = $(this).attr('href').split('page=')[1] || 1;
          order_return_list_load(page);
      });

      function order_return_list_load(page) {
          let queryString = new URLSearchParams({ page }).toString();

          history.replaceState(null, null, '?' + queryString);

          $.ajax({
              url: '{{ route("order.return.list", $slug) }}?' + queryString,
              type: 'GET',
              success: function(response) {
                  $('.order_return_list').attr('aria-busy', 'false').html(response.html);
              },
              error: function(xhr, status, error) {
                  $('.order_return_list').attr('aria-busy', 'false').html(
                      '<p class="text-red-600">{{ __('Something went wrong, please try again.') }}</p>');
                  console.error('AJAX error:', error, xhr.responseText);
              }
          });
      }
    </script>
@endpush
