
            @if ($product->variant_product == 1)
            <div class="flex flex-wrap items-center gap-5 mb-5">
                    @php
                        /*
                         * `GAP-247`'s STOREFRONT TWIN -- `P3-F118` fixed the API handler and this
                         * view has the same shape. MEASURED 2026-12-13: a product with
                         * `variant_product = 1` and a null `product_attribute` makes
                         * `json_decode()` return null and the `@foreach` below raise
                         * *"foreach() argument must be of type array|object, null given"* --
                         * HTTP 500 on an ordinary product page, for a shopper, on the storefront.
                         * `StorefrontProductDetailVariantCrashTest` closed exactly this for
                         * `ApiController::product_detail`; the web page was never driven with such
                         * a row, so the twin survived.
                         *
                         * THE EMPTY ARRAY IS THE PATTERN THIS REPOSITORY ALREADY USES TWICE, not an
                         * invention: `pos/product_variant.blade.php` writes
                         * `if (empty($variant)) { $variant = []; }` at the same point, and
                         * `front_end/theme_common_table.blade.php` guards its loop with
                         * `@if (!is_null($product->product_attribute))`. An empty variant list
                         * renders the page with no selector, which is what a variant product with
                         * no attributes configured actually is.
                         *
                         * Reachability is the same as the API twin's and is why this is a defect
                         * rather than an emergency: the merchant panel always writes
                         * `product_attribute` beside `variant_product = 1`, so the row arrives from
                         * the importer, the API, or a partial write.
                         */
                        $variant = json_decode($product->product_attribute) ?? [];
                        $varint_name_array = [];
                        if (!empty($product->DefaultVariantData->variant)) {
                            $varint_name_array = explode('-', $product->DefaultVariantData->variant);
                        }
                    @endphp
                    @foreach ($variant as $key => $value)
                        @php
                            $p_variant = App\Models\Utility::ProductAttribute($value->attribute_id);
                            $attribute = json_decode($p_variant);
                            $propertyKey = 'for_variation_' . $attribute->id;
                            $variation_option = $value->$propertyKey;
                        @endphp
                              @if ($variation_option == 1)
                                <div class="flex items-center gap-2">
                                    <div class="product-labl mb-0 inline_lable font-semibold">{{ $attribute->name.__(" : ") }}</div>
                                        <div class="inline_contant">
                                        <select data-product="{{ $product->id }}" class="custom-select-btn product_variatin_option variant_loop radio-btn rounded-[6px]"  name="varint[{{ $attribute->name }}]">
                                                @php
                                                    /*
                                                     * P4-F119. This used to be two nested loops
                                                     * doing `ProductAttributeOption::where('id', $p)`
                                                     * per token -- an ID lookup. The merchant EDIT
                                                     * form posts TERMS (its <option> carries no
                                                     * value attribute), so every product that had
                                                     * been edited rendered this selector EMPTY, and
                                                     * an empty selector means the shopper cannot
                                                     * choose a variant, which means add-to-cart is
                                                     * refused: the product silently stopped selling.
                                                     * The helper resolves either shape, with the
                                                     * store predicate this lookup never had.
                                                     */
                                                    $optionValues = \App\Support\Commerce\VariantOptionTerms::forAttribute(
                                                        $product,
                                                        $attribute->id ?? $value->attribute_id,
                                                        $value->values ?? []
                                                    );
                                                @endphp
                                                <option value="">
                                                    {{ __('Select an option') }}
                                                </option>

                                                @if (is_array($optionValues))
                                                    @foreach ($optionValues as $optionValue)
                                                        <option>{{ $optionValue }}</option>
                                                    @endforeach
                                                @endif
                                            </select>
                                    </div>
                                </div>
                            @endif
                    @endforeach
                </div>
            @endif