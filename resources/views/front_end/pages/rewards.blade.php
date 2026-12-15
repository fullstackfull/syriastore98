@extends('front_end.layouts.app')

@section('page-title')
{{ __('Rewards') }}
@endsection

@section('content')
{{--
    `P04-RET-03`. The second of the two account screens that existed with no entrance; see
    `front_end/pages/returns.blade.php` for the structure, the landmark decision and why the panel
    heading is a translated string rather than a theme setting.

    `reward_list()` holds this screen's store and customer predicates, so this page reads nothing.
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
                            <h2 class="font-heading font-bold md:text-2xl text-xl" id="rewards-heading">
                                {{ __('Rewards') }}
                            </h2>
                            <a href="{{ route('order', $store->slug) }}"
                                class="text-primary hover:underline text-sm font-medium">
                                {{ __('Order History') }}
                            </a>
                        </div>

                        {{-- Filled by the gated fragment route; see the script below. --}}
                        <div class="reward_list" aria-busy="true" aria-labelledby="rewards-heading"></div>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>
@endsection

@push('page-script')
    <script>
      {{-- The host side of the pagination contract; `front_end/pages/returns.blade.php` records why. --}}
      $(document).ready(function() {
          let urlParams = new URLSearchParams(window.location.search);
          reward_list_load(urlParams.get('page') || 1);
      });

      $(document).on('click', '.reward_list .pagination a', function(e) {
          e.preventDefault();
          let page = $(this).attr('href').split('page=')[1] || 1;
          reward_list_load(page);
      });

      function reward_list_load(page) {
          let queryString = new URLSearchParams({ page }).toString();

          history.replaceState(null, null, '?' + queryString);

          $.ajax({
              url: '{{ route("reward.list", $slug) }}?' + queryString,
              type: 'GET',
              success: function(response) {
                  $('.reward_list').attr('aria-busy', 'false').html(response.html);
              },
              error: function(xhr, status, error) {
                  $('.reward_list').attr('aria-busy', 'false').html(
                      '<p class="text-red-600">{{ __('Something went wrong, please try again.') }}</p>');
                  console.error('AJAX error:', error, xhr.responseText);
              }
          });
      }
    </script>
@endpush
