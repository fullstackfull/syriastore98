{{--
    P04-RET-03 -- PAGINATION FOR AN ACCOUNT FRAGMENT LOADED OVER AJAX.

    WHY THIS EXISTS AT ALL: the two fragments that use it had pagination controls that COULD NOT
    WORK, and the reason is the one worth recording. Both called a host function by name --
    `get_order(url)` in `front_end/sections/order_return_list.blade.php` and `get_reward(url)` in
    `front_end/sections/reward_list.blade.php` -- and a repository-wide search for either name
    finds ONLY those two call sites. Nothing in `resources/`, `themes/`, `public/` or `app/`
    defines either function. So both fragments assumed a host page that does not exist, and
    clicking either control raised a ReferenceError and did nothing.

    The second defect was independent of the first and would have survived fixing it: the previous
    URL was computed under `if ($paginator->currentPage() < 1)`, and `currentPage()` is never below
    one, so `$previousPageUrl` was ALWAYS the empty string. Back was dead by arithmetic as well as
    by the missing function. The page size was hardcoded too -- the whole block rendered only under
    `total() > 10`, which is the paginator's size restated as a literal; `lastPage() > 1` below asks
    the question directly and stays correct if either handler's `paginate()` argument changes.

    THE SHAPE IS BORROWED FROM THE ONE ACCOUNT FRAGMENT THAT IS ALREADY REACHABLE.
    `front_end/pages/order_list_filter.blade.php` paginates with ANCHORS inside `.pagination`, and
    its host (`front_end/pages/order.blade.php`) intercepts `$(document).on('click',
    '.pagination a')` and reads `page=` off the href. That is the pattern the storefront already
    runs, so the two screens here adopt it instead of naming a host function: an anchor needs no
    host function to exist, is focusable and activable by keyboard with no `tabindex`, and carries a
    real `href` so the browser shows where it goes. The undefined-function assumption is therefore
    DELETED rather than satisfied.

    `order_list_filter.blade.php` IS NOT CHANGED TO USE THIS PARTIAL, deliberately. That file is a
    reachable, tested surface and this is a navigation slice; converting it would put a refactor of
    live code inside a change whose whole purpose is to make two other screens reachable. The
    duplication is one pattern in two places, not a duplicated FIGURE, and the partial is here for
    that file to adopt in its own slice.

    NO PHYSICAL-DIRECTION UTILITY APPEARS BELOW. `text-right`/`text-left`/`ml-*`/`mr-*` are real
    Tailwind utilities -- the storefront loads the runtime JIT build, which picks up classes on
    nodes inserted after load -- so a physical direction here would be wrong on every Arabic page.
    Both fragments carried `text-right` on their old summary line for exactly that reason.

    COLOURS ARE TAILWIND UTILITIES THAT `public/css/storefront-appearance.css` ALREADY RE-POINTS.
    `border-gray-300`, `text-gray-500`, `text-gray-700`, `bg-gray-50`, `bg-primary` and
    `border-primary` are all in the fixed set that layer maps to design-system tokens under
    `[data-ss-theme="dark"]`, so dark mode needs nothing added here and nothing added to that file
    -- whose own header records that no rule in it touches light mode.
--}}
@php
    /* `?? null`, because a partial cannot see what it was not handed. */
    $ssPaginator = $paginator ?? null;
@endphp
@if ($ssPaginator !== null && $ssPaginator->lastPage() > 1)
    <nav class="flex justify-center md:mt-8 mt-5 pagination-wrapper" aria-label="{{ __('Pagination') }}">
        <div class="flex flex-wrap items-center justify-center gap-2 pagination">
            @if ($ssPaginator->onFirstPage())
                <span class="py-2 px-4 rounded-md border border-gray-300 text-gray-500 text-sm cursor-not-allowed">
                    {{ __('Previous') }}
                </span>
            @else
                <a href="{{ $ssPaginator->previousPageUrl() }}"
                    class="py-2 px-4 rounded-md border border-gray-300 text-gray-700 text-sm hover:bg-gray-50 transition-all duration-300">
                    {{ __('Previous') }}
                </a>
            @endif

            <span class="py-2 px-4 rounded-md border border-primary bg-primary/10 text-sm font-medium">
                {{ __('Page') }} {{ $ssPaginator->currentPage() }} / {{ $ssPaginator->lastPage() }}
            </span>

            @if ($ssPaginator->hasMorePages())
                <a href="{{ $ssPaginator->nextPageUrl() }}"
                    class="py-2 px-4 rounded-md border border-gray-300 text-gray-700 text-sm hover:bg-gray-50 transition-all duration-300">
                    {{ __('Next') }}
                </a>
            @else
                <span class="py-2 px-4 rounded-md border border-gray-300 text-gray-500 text-sm cursor-not-allowed">
                    {{ __('Next') }}
                </span>
            @endif
        </div>
    </nav>
@endif
