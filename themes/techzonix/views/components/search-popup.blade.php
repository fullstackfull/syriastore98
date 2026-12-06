@props(['slug' => null])

{{-- THE MOBILE SEARCH POPUP SUBMITS FOR REAL -- CUST-003, 2026-12-06.

     Measured before the change: this form had NO method and NO action, and its input had NO name
     at all, so a submit sent nothing and reloaded whatever page the shopper was on. The term was
     carried only by the jQuery handler that intercepts the submit
     (front_end/jQueryRoute.blade.php's handleSearch, bound to this form and this input by id), so
     the moment that script was missing the control was decoration.

     WHAT THE CONVERSION DOES AND DOES NOT FIX, because overstating it would be worse than leaving
     it. The container is opened by each theme's own custom.js removing a hidden class, and the
     toggle that opens it is a button with a click listener -- so this popup still needs script to
     be seen at all, and converting the form does not make it a no-script path. What it fixes is
     the case where the two independent scripts disagree: the theme's vanilla custom.js opens the
     popup and the jQuery handler is absent or errored, which today leaves a shopper typing into a
     control that answers by reloading the page empty. It also gives the form a DESTINATION it
     never had.

     THE NARROW-VIEWPORT NO-SCRIPT PATH IS THE CATALOGUE PAGE'S OWN SEARCH FIELD, built in the
     same row (front_end/pages/product-list.blade.php, the catalogue-search section), which is a
     real GET form on a page a shopper can reach from any link. The header's desktop form is the
     wide-viewport one. This popup is the third surface, and it is the one that cannot stand alone.

     THE TERM IS CARRIED IN search_product, the key the catalogue handler reads first
     (HomeController::product_page), which is also the key the desktop header form uses. The ids
     are unchanged, so the scripted behaviour is byte-identical to today's: handleSearch still
     binds this form, still calls preventDefault, and still reads the input by id rather than by
     name. --}}
<!-- Search Popup -->
<div id="search-popup-container" class="fixed flex items-center justify-center inset-0 z-50 hidden">
    <div class="search-popup relative bg-white rounded-lg shadow-xl max-w-2xl w-full mx-4 md:p-6 p-4">
        <form id="mobile-search-form" method="GET" action="{{ $slug ? route('page.product-list', $slug) : url()->current() }}">
            <div class="flex justify-between items-center md:mb-5 mb-4">
                <h3 class="text-xl font-bold text-gray-800">{{ __('Search Products')}}</h3>
                <button type="button" id="close-search" class="text-gray-500 hover:text-primary transition-colors">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>

            <div class="relative mb-6">
                <input type="text" id="search-input" name="search_product"
                    placeholder="{{ __('What are you looking for?') }}"
                    aria-label="{{ __('Search Products') }}"
                    class="w-full form-input pe-10">
                <button type="button" aria-hidden="true" tabindex="-1" class="absolute ltr:right-4 rtl:left-4 top-3 flex">
                    <i class="fas fa-search text-gray-400"></i>
                </button>
            </div>
            <button class="w-full btn-primary">
                {{ __('Search Now') }}
            </button>
        </form>
    </div>
</div>