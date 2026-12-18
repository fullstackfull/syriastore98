<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\Store;
use Illuminate\Http\Request;
use App\DataTables\ProductQuestionDataTable;
use Illuminate\Support\Facades\Cache;

class ProductQuestionController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(ProductQuestionDataTable $dataTable)
    {
        if(auth()->user() && auth()->user()->isAbleTo('Manage Product Question'))
        {
            return  $dataTable->render('product-question.index');
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */

    /**
     * P2.5-PKG-B. Does the caller own this product question?
     *
     * `ProductQuestion` is absent from `config/tenancy.php`'s `scoped_models`, so
     * `StoreScope::isActiveFor()` short-circuits and the global scope adds NO predicate for any
     * principal -- `ProductQuestion::find($id)` reaches every tenant's rows.
     *
     * MEASURED in `ContentFamilyCrossTenantTest` before this guard existed: all seven controllers
     * of this shape failed their cross-tenant cases while all seven positive controls passed, so
     * the fixtures were sound and the holes were real.
     *
     * Fails closed when either side is absent -- a row with a NULL `store_id` matches no store
     * predicate anywhere in the application and must not become visible here. No operator limb,
     * as on `ProductBrandController::callerOwnsBrand()`.
     */
    private function callerOwnsQuestion(?ProductQuestion $question): bool
    {
        $user = auth()->user();

        if ($user === null || $question === null) {
            return false;
        }

        $currentStore = getCurrentStore($user->id);

        return ! empty($currentStore)
            && ! empty($question->store_id)
            && (int) $question->store_id === (int) $currentStore;
    }

    public function edit($id)
    {
        $question = ProductQuestion::find($id);


        // P2.5-PKG-B. The reply modal had no permission check AND no tenant predicate.
        if (! $this->callerOwnsQuestion($question)) {
            abort(404);
        }
        return view('product-question.edit', compact('question'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        if(auth()->user() && auth()->user()->isAbleTo('Replay Product Question'))
        {
            $question = ProductQuestion::find($id);
            // P2.5-PKG-B. Permission was checked, owner was not. The guard precedes the delete.
            if (! $this->callerOwnsQuestion($question)) {
                abort(404);
            }

            $validator = \Validator::make(
                $request->all(),
                [
                    'answers' => 'required',
                ]
            );
            if($validator->fails())
            {
                $messages = $validator->getMessageBag();
                return redirect()->back()->with('error', $messages->first());
            }
            $question->question  = $request->question;
            $question->answers  = $request->answers;
            $question->created_by = auth()->user()->id;

            $question->save();
            return redirect()->back()->with('success', 'Answers successfully updated.');
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if(auth()->user() && auth()->user()->isAbleTo('Delete Product Question'))
        {
            $question = ProductQuestion::find($id);
            // P2.5-PKG-B. Permission was checked, owner was not. The guard precedes the delete.
            if (! $this->callerOwnsQuestion($question)) {
                abort(404);
            }

            $question->delete();
            return redirect()->back()->with('success', __('Product Question delete successfully.'));
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    public function Question(Request $request,$slug ,$id)
    {
        $return['html'] = view('front_end.pages.product_question',compact('id', 'slug'))->render();
        return response()->json($return);
    }

    /**
     * `CUST-005` «الأسئلة» — a shopper asks a question about a product, with or without JavaScript.
     *
     * A STOREFRONT WRITER, reached at `POST {storeSlug?}/product-question` with a cookie session and
     * no bearer token. The storefront offers a server-rendered form in the product page's Q&A tab
     * (`theme_common_table.blade.php`), so this door works with scripting off; the shipped modal
     * posts to the same door when scripting is on. A guest may ask — the auth check that used to sit
     * here is intentionally absent, and `customer_id` stays null for one.
     *
     * THREE PREDICATES THIS HANDLER MUST OWN, because no scope supplies them (2026-12-18 hardening):
     *
     *   * the STORE. `getStore()` returns null for a slug that is not a store, and the previous
     *     version dereferenced `$store->id` straight away — an HTTP 500 on any bad slug. Refused in
     *     the store's absence with the writer family's own sentence.
     *   * the PRODUCT belongs to THIS store. `product_id` came from the caller and was written
     *     unchecked, so a question could be filed against ANOTHER tenant's product — `Product` is
     *     absent from `config/tenancy.php`'s `scoped_models`, so `Product::find($id)` reaches every
     *     tenant's catalogue (the S19 shape). The row is now keyed on a product proven to be this
     *     store's, exactly as `Api\ApiController::add_review()` does it, and the id written is the
     *     verified product's own — never the request's.
     *   * the PRINCIPAL. `customer_id` is merged from `auth('customers')` and never from the body,
     *     so a posted `customer_id` cannot attribute a question to another shopper.
     */
    public function product_question(Request $request ,$storeSlug){
        $store = getStore($storeSlug);

        if (empty($store)) {
            return redirect()->back()->with('error', __('Store not found.'));
        }

        $validator = \Validator::make(
            $request->all(),
            [
                'question' => 'required',
                'product_id' => 'required',
            ]
        );
        if($validator->fails())
        {
            $messages = $validator->getMessageBag();
            return redirect()->back()->with('error', $messages->first());
        }

        $target = Product::where('id', $request->product_id)
            ->where('store_id', $store->id)
            ->first();

        if (empty($target)) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        $product            = new ProductQuestion();
        $product->question  = $request->question;
        $product->customer_id = null;
        if(auth('customers')->user())
        {
            $product->customer_id = auth('customers')->user()->id ?? null;
        }
        $product->store_id  =  $store->id;
        $product->product_id  = $target->id;
        $product->save();

        return redirect()->back()->with('success', __('Question successfully Created.'));

    }

    public function more_question($slug , $id)
    {
        $question = ProductQuestion::where('product_id', $id)->where('store_id',getCurrentStore())->get();
        return view('front_end.more_question',compact('slug','question') );

    }
}
