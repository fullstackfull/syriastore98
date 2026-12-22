

<head>
    <meta name="csrf-token" content="{{ csrf_token() }}">
</head>
@php
    $store    = \App\Models\Store::where('slug', $data['slug'])->first();
    $slug = $data['slug'];
    $paymentwall_public_key = \App\Models\Utility::GetValueByName('paymentwall_public_key', $store->id);
    $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
    $encode_product = json_encode($data['cartlist']['product_list']);
    // GAP-1399. The shopper's own number, and the crash site: an absent key was
    // `Undefined array key` -- HTTP 500 on process-order with payment_type=whatsapp. No code in
    // app/ reads this key at all, so nothing there owns the invariant; the coalesce makes the
    // view safe whichever handler fills $data, and RelayChannel::printableRelayNumber() answers
    // the other shape (an array, which this cannot).
    $wts_number = $data['wts_number'] ?? '';
@endphp
<input type="hidden" id="return_url">
<script src="{{ asset('js/jquery-3.6.0.min.js') }}"></script>
<script src="{{ asset('js/jquery.form.js') }}"></script>
<script src="{{ asset('assets/js/plugins/notifier.js') }}"></script>
<script src="{{ asset('js/custom.js') }}" defer="defer"></script>
<script>
    $( document ).ready(function () {
            var product_array = '{{$encode_product}}';
            var product = JSON.parse(product_array.replace(/&quot;/g, '"'));
            var order_id = '{{$order_id = time()}}';
            var wts_number = '{{$wts_number}}';
            var total_price = $('#Subtotal .total_price').attr('data-value');
            var coupon_id = $('.hidden_coupon').attr('data_id');
            var dicount_price = $('.dicount_price').html();

            var data = {
                type: 'whatsapp',
                product: product,
                order_id: order_id,
                coupon_id: coupon_id,
                dicount_price: dicount_price,
                total_price: total_price,
                wts_number: wts_number
            }

            getWhatsappUrl(dicount_price, total_price, coupon_id, data);

            $.ajax({
                url: '{{ route('user.whatsapp',$store->slug) }}',
                method: 'POST',
                data: data,
                headers: {
                    'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
                },
                success: function (data) {
                    $('#loader').fadeOut();
                    if (data.status == 'success') {
                        setTimeout(function () {
                        var get_url_msg_url = $('#return_url').val();
                        var append_href = get_url_msg_url;
                        window.open(append_href, '_blank');
                    }, 100);

                    setTimeout(function () {
                        var queryParams = {
                            data: data.data
                        };
                        var queryString = $.param(queryParams);

                        var url = '{{ route("order.complete", [$store->slug]) }}?' + queryString;
                        url = url.replace(':id', data.order_id);

                        window.location.href = url;
                    }, 1000);

                    } else {
                    $('#owner-whatsapp').prop('disabled',false);
                    show_toastr("Error", (data.data && data.data.message) || data.message, "error");
                    }

                }
            });


        });


        //for create/get Whatsapp Url
        function getWhatsappUrl(coupon = '', finalprice = '', coupon_id = '', data = '') {
            $.ajax({
                url: '{{ route('get.whatsappurl',$store->slug) }}',
                method: 'post',
                data: {dicount_price: coupon, finalprice: finalprice, coupon_id: coupon_id, data: data},
                headers: {
                    'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
                },
                success: function (data) {
                    $('#loader').fadeOut();
                    $('#return_url').attr('value', data);
                    $('#return_url').val(data);
                }
            });
        }

</script>
