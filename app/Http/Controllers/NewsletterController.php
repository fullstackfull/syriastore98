<?php

namespace App\Http\Controllers;

use App\Models\Newsletter;
use Illuminate\Http\Request;
use App\Models\Store;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\NewsletterExport;
use Cookie;
use App\DataTables\NewsletterDataTable;
use Illuminate\Support\Facades\Cache;

class NewsletterController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, NewsletterDataTable $dataTable)
    {
        // GAP-218. `isAbleTo()` alone refuses the platform operator -- Laratrust has no
        // super-admin bypass and no role holds this name on a database built from source. The
        // predicate is the one `couponReadRefusal()` has used since 2026-10-28; it deliberately
        // does NOT admit a tenant owner without the permission (see the class docblock).
        if ($refusal = \App\Services\MarketingScreenAccess::refusal(auth()->user(), 'Manage Newsletter')) {
            return redirect()->back()->with('error', __($refusal));
        }

        {
            /*
             * MKT-002. The merchant's filter selection survives navigation and reload.
             *
             * INSIDE THE PERMISSION GATE, deliberately: a caller who may not see this list never
             * reads or writes the memory, and never learns from a redirect that one exists.
             *
             * THE RESTORE IS A 302, NOT A CLIENT-SIDE FILL. yajra sets the table's `ajax.url` to
             * `url()->full()` as evaluated when the page RENDERS, so filling the controls -- or
             * rewriting the query with `history.replaceState` -- would leave the table's second leg
             * requesting the UNFILTERED url: the page would look filtered and the rows would not be.
             * A redirect makes a restored request byte-identical to a typed one. This is
             * `ProductController::index`'s reasoning, which applies here for the same reason.
             */
            if ($request->has(\App\Services\TableFilterMemory::CLEAR)) {
                \App\Services\TableFilterMemory::forget('newsletter');

                return redirect()->route('newsletter.index');
            }

            if (\App\Services\TableFilterMemory::shouldRestore($request)) {
                $remembered = \App\Services\TableFilterMemory::recall('newsletter');

                if ($remembered !== []) {
                    return redirect()->route('newsletter.index', $remembered)
                        ->with('ss_filters_restored', true);
                }
            }

            \App\Services\TableFilterMemory::remember($request, 'newsletter');

            return $dataTable->render('newsletter.index');
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $parameters = $request->query();
        $slug = null;
        foreach ($parameters as $key => $value) {
            $slug = $key;
        }
        $store = getStore($slug);
        if (!$store) {
            abort(404);
        }

        /*
         * D-27 (`P01-LEDGER-MIG-04`, 2026-12-06). UNIQUENESS IS PER STORE, NOT PLATFORM-WIDE.
         *
         * This read `['required','unique:newsletters']`, which has no tenant term: a shopper who
         * had subscribed to ANY store on the platform was refused here, and the message the second
         * merchant's storefront printed -- *"The email has already been taken"* -- also disclosed
         * that the address is a subscriber somewhere else. `App\Services\NewsletterSubscription`
         * states the rule once, because `ApiController::subscribe()` and
         * `AccountProfileController::add_newsletter()` share it and three handlers must not
         * disagree about what a duplicate is.
         *
         * `$store` is the row `getStore()` resolved from the route's slug, and `$store->id` is the
         * SAME value the insert below writes -- a predicate over a different store would be
         * checking a list the row never joins.
         */
        $validator = \Validator::make(
            $request->all(),
            [
                'email' => [
                    'required',
                    \App\Services\NewsletterSubscription::uniqueEmailRule((int) $store->id),
                ],
            ]
        );
        if($validator->fails())
        {
            $messages = $validator->getMessageBag();
            return redirect()->back()->with('error', $messages->first());
        }

        $newsletter                 = new Newsletter();
        $newsletter->email         = $request->email;
        if(auth('customers')->user())
        {
            $newsletter->customer_id         = auth('customers')->user()->id;
        }
        else{
            $newsletter->customer_id         = '0';
        }
        $newsletter->store_id       = $store->id;
        $newsletter->save();

        return redirect()->back()->with('success', __('Newsletter successfully subscribe.'));
    }

    /**
     * Display the specified resource.
     */
    public function show(Newsletter $newsletter)
    {
        // P2.5-PKG-B. AN EMPTY BODY IS STILL AN EXISTENCE ORACLE. Route model binding resolves
        // the row BEFORE this method runs, and `Newsletter` is absent from scoped_models, so the
        // response was an empty 200 for a row in ANY store and 404 only for one existing nowhere.
        // Nothing in the repository references `newsletter.show`, so the route is left registered and
        // simply refuses what it must not serve -- a smaller change than withdrawing a URL.
        if (! $this->callerOwnsNewsletter($newsletter)) {
            abort(404);
        }
    }

    /**
     * Show the form for editing the specified resource.
     */

    /**
     * P2.5-PKG-B. Does the caller own this newsletter subscriber?
     *
     * `Newsletter` is absent from `config/tenancy.php`'s `scoped_models`, so
     * `StoreScope::isActiveFor()` short-circuits and the global scope adds NO predicate for any
     * principal -- route model binding reaches every tenant's rows.
     *
     * MEASURED in `ContentFamilyCrossTenantTest` before this guard existed: all seven controllers
     * of this shape failed their cross-tenant cases while all seven positive controls passed, so
     * the fixtures were sound and the holes were real.
     *
     * Fails closed when either side is absent -- a row with a NULL `store_id` matches no store
     * predicate anywhere in the application and must not become visible here. No operator limb,
     * as on `ProductBrandController::callerOwnsBrand()`.
     */
    private function callerOwnsNewsletter(?Newsletter $newsletter): bool
    {
        $user = auth()->user();

        if ($user === null || $newsletter === null) {
            return false;
        }

        $currentStore = getCurrentStore($user->id);

        return ! empty($currentStore)
            && ! empty($newsletter->store_id)
            && (int) $newsletter->store_id === (int) $currentStore;
    }

    public function edit(Newsletter $newsletter)
    {
        // P2.5-PKG-B. AN EMPTY BODY IS STILL AN EXISTENCE ORACLE: binding resolves the row first, so the
        // response was an empty 200 for a subscriber in ANY store and 404 only for one existing
        // nowhere. Same shape closed on five controllers in F-SEC-02.
        if (! $this->callerOwnsNewsletter($newsletter)) {
            abort(404);
        }

        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Newsletter $newsletter)
    {
        // P2.5-PKG-B. AN EMPTY BODY IS STILL AN EXISTENCE ORACLE, and this one survived the hand
        // census for a SECOND structural reason: that regex required the model to be the FIRST
        // parameter, so `(Request $request, Newsletter $x)` was never examined. Found only by
        // `OwnedResourceMethodsAreGuardedTest`, which walks the real route table by reflection.
        //
        // The method is an unimplemented resource stub and stays inert -- the guard changes
        // nothing for a caller who owns the row, and removes the oracle for one who does not.
        if (! $this->callerOwnsNewsletter($newsletter)) {
            abort(404);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Newsletter $newsletter)
    {
        
        if(auth()->user() && auth()->user()->isAbleTo('Delete Newsletter'))
        {
            // P2.5-PKG-B. Permission was checked, owner was not. The guard precedes the delete.
            if (! $this->callerOwnsNewsletter($newsletter)) {
                abort(404);
            }

            $newsletter->delete();
            return redirect()->back()->with('success', __('Email Newsletter delete successfully.'));
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * P2.5-PKG-B. THIS HAD NO PERMISSION CHECK AT ALL.
     *
     * Four lines, routed at `routes/web.php:1402` inside the ['auth','xss','setlocate','verified']
     * group, returning the store's ENTIRE SUBSCRIBER EMAIL LIST as a spreadsheet.
     * `NewsletterExport::collection()` scopes to `getCurrentStore()`, so this is a WITHIN-TENANT
     * bypass and not a cross-tenant one -- but the payload is personal data and a staff member
     * holding ZERO permissions could download it. MEASURED in
     * `ContentFamilyCrossTenantTest::test_the_newsletter_export_refuses_a_principal_with_no_permission`
     * before this check existed.
     *
     * `Manage Newsletter` and not a new name: `index()` already requires exactly that. Found by
     * the tenant-authz review of the seven-controller tenancy fix; it is an authorization gap
     * rather than a tenancy one, which is why neither census surfaced it.
     *
     * CORRECTED 2026-11-22, GAP-218. This docblock used to add that "anyone who can SEE the
     * button already holds the permission, and this locks nobody out", on the grounds that the
     * export button sits on a page the principal cannot reach. THAT PREMISE DIED THE MOMENT THE
     * PLATFORM OPERATOR WAS ADMITTED TO `index()`: the button is gated on the Subscribe module
     * and the plan, not on a permission, so an operator could open the list, see the button, and
     * meet `Permission denied.` on every press.
     *
     * That is the 2026-10-28 coupon asymmetry inverted -- that decision removed "the operator can
     * export a book they cannot open"; this would have added "the operator can open a list they
     * cannot export". Routing both doors through one predicate is what stops the pair drifting
     * again, which is the whole reason the predicate was extracted.
     */
    public function fileExport()
    {
        if ($refusal = \App\Services\MarketingScreenAccess::refusal(auth()->user(), 'Manage Newsletter')) {
            return redirect()->back()->with('error', __($refusal));
        }

        $fileName = 'Newsletter.xlsx';
        return Excel::download(new NewsletterExport, $fileName);
    }
}
