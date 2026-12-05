<?php

namespace App\Http\Controllers;

use App\Models\TaxOption;
use App\Models\Store;
use App\Models\Tax;
use Illuminate\Http\Request;

class TaxOptionController extends Controller
{

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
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
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(TaxOption $taxOption)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(TaxOption $taxOption)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, TaxOption $taxOption)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(TaxOption $taxOption)
    {
        //
    }

    public function taxSettings(Request $request)
    {
        session()->put(['setting_tab' => 'tax_opt_setting']);
        if(auth()->user() && auth()->user()->isAbleTo('Manage Tax-option'))
        {
            $validator = \Validator::make(
                $request->all(),
                [
                    'price_type' => 'required',
                    'shop_price' => 'required',
                    'checkout_price' => 'required',

                ]
            );

            if($validator->fails())
            {
                $messages = $validator->getMessageBag();
                return redirect()->back()->with('error', implode(' ', $messages->all()));
            }
            // Prepare data for database insertion/update
            $post['price_type']          = $request->price_type;
            $post['round_tax']           = $request->round_tax;
            /*
             * `P4-F080`. THE POSTED `tax_id` IS CONSTRAINED TO A TAX THIS STORE OWNS.
             *
             * It went in verbatim: `$post['tax_id'] = $request->tax_id`. `Tax` is NOT in
             * `config/tenancy.php`'s `scoped_models`, so nothing supplied a predicate, and a
             * merchant holding `Manage Tax-option` could store ANOTHER store's `taxes.id` -- or a
             * number naming no row at all -- in their own store's settings.
             *
             * ZERO MONEY IMPACT TODAY, and that is asserted rather than assumed:
             * `tax_options.tax_id` is read by exactly one thing, the `Form::select` default on
             * `setting/tax_opt_setting.blade.php`, repopulating itself; what charges tax is the tax
             * on the PRODUCT (`Tax::TaxCount()` takes `$data['product_tax_id']`). Recorded as
             * `GAP-060 WS5` and now pinned by `TaxOptionTaxIdOwnershipTest`, so if anything ever
             * starts pricing from this column that test fails rather than the assessment silently
             * becoming wrong. It is stored cross-tenant state all the same, which is a latent
             * hazard the moment a reader appears.
             *
             * AN ID THE STORE DOES NOT OWN IS TREATED EXACTLY AS AN OMITTED ONE, because it is not
             * a choice the merchant can make -- so it takes the branch that already existed rather
             * than a new refusal, which would be a new business rule.
             *
             * WHAT IS DELIBERATELY NOT FIXED: the `else` arm REPLACES whatever the merchant had
             * chosen whenever the form is saved without the field, with an unordered `->first()` or
             * with NULL. That is the worse correctness bug `P4-F080` names, and making a save
             * PRESERVE the value changes what a save does, with no owner decision and no
             * user-visible benefit while nothing reads the column. It is PINNED by
             * `test_a_save_without_the_field_replaces_the_stored_choice`, which says to invert it
             * if that decision is taken.
             */
            $ssOwnedTaxId = empty($request->tax_id) ? null : Tax::where('id', $request->tax_id)
                ->where('store_id', getCurrentStore())
                ->value('id');

            if(!empty($ssOwnedTaxId)){
                $post['tax_id'] = $ssOwnedTaxId;
            }else{
                $tax = Tax::where('store_id' ,getCurrentStore())->first();
                $post['tax_id'] = $tax->id ?? null;
            }
            // J183: `display_tax_option` was assigned here and read by NOTHING under `app/`. The owner ruled the control redundant, so the
            // select is gone from `setting/tax_opt_setting.blade.php` and so is the write. Stored rows are left alone; nothing reads them.
            $post['price_suffix']        = $request->price_suffix;

            if ($request->price_type == 'inclusive' && ($request->shop_price != 'including' || $request->checkout_price != 'including')) {
                $post['shop_price'] = 'including';
                $post['checkout_price'] = 'including';
                $messages = 'Consistent tax settings: Prices should be uniform with or without taxes to prevent rounding errors.';
            } elseif ($request->price_type == 'exclusive' && ($request->shop_price != 'exclusive' || $request->checkout_price != 'exclusive')) {
                $post['shop_price'] = 'exclusive';
                $post['checkout_price'] = 'exclusive';
                $messages = 'Consistent tax settings: Prices should be uniform with or without taxes to prevent rounding errors.';
            } else {
                $post['shop_price'] = $request->shop_price;
                $post['checkout_price'] = $request->checkout_price;
                $messages = 'Tax-option setting successfully updated.';
            }
            
            // Iterate over the data and insert/update in the 'tax_options' table
            foreach ($post as $key => $data) {
                TaxOption::updateOrCreate(
                    [
                        'name' => $key,
                        'store_id' => getCurrentStore()
                    ],
                    [
                        'value'         => $data,
                        'name'          => $key,
                        'store_id'      => getCurrentStore(),
                        'created_by'    => auth()->user()->id,
                    ]
                );
            }

            // Redirect back with success message
            return redirect()->back()->with('success', $messages);
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }
}
