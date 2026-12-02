<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="author" content="authorizenet">
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>{{ __('Authorizenet Plan Payment') }}</title>
    <meta name="description" content="authorizenet">
    <meta name="keywords" content="authorizenet">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@100;200;300;400;500;600;700;800;900&display=swap"
        rel="stylesheet">
    <link rel="icon" href="{{ asset('public/authorizenet/assets/images/favicon.png') }}">
    <link rel="stylesheet" href="{{ asset('public/authorizenet/assets/css/style.css') }}">
    <link rel="stylesheet" href="{{ asset('public/authorizenet/assets/css/main-style.css') }}">
    <link rel="stylesheet" href="{{ asset('public/authorizenet/assets/css/responsive.css') }}">
    <link rel="stylesheet" href="{{ asset('public/authorizenet/assets/css/daterangepicker.css') }}">
    <style>
        .expiration input {
            border: 0;
        }
    </style>
</head>
<body class="theme-1">
    <section class="payment-sec">
        <div class="container">
            <div class="card">
                <div class="card-body w-100">
                    <div class="payment-logo text-center pb-3">
                        <img src="public/authorizenet/assets/images/payment-logo.jpg" alt="payment-logo" loading="lazy">
                    </div>
                    <form class="payment-form" method="post" action="{{ route('plan.get.authorizenet.status') }}">
                        @csrf
                        <input type="hidden" name="data"  value="{{$data}}">

                        <div class="row">
                            <div class="col-12">
                                <div class="form-group mb-3">
                                    <label for="authorizenet_plan_owner_name" class="d-block mb-1">{{ __('Owner Name') }} <span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" id="authorizenet_plan_owner_name" type="text" placeholder="Name" value="{{ Auth::user()->name }}" disabled>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="form-group mb-3">
                                    <label for="authorizenet_plan_amount" class="d-block mb-1">{{ __('Amount') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <div class="input-group">
                                        <span class="input-group-prepend"><span
                                                class="input-group-text">{{ $payment_setting['CURRENCY_NAME'] ? $payment_setting['CURRENCY_NAME'] : 'USD' }}</span></span>
                                                <input class="form-control" id="authorizenet_plan_amount" type="number" placeholder="Amount" value="{{ $price }}" disabled>
                                    </div>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="form-group mb-3">
                                    <label for="authorizenet_plan_card_number" class="d-block mb-1">{{ __('Card Number') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" pattern="\d{16}"  type="text" placeholder="Enter Card Number" id="authorizenet_plan_card_number" name="cardNumber" required>
                                    <small class="form-text text-muted">{{ __('Please enter a 16-digit card number.') }}</small>
                                </div>
                            </div>
                            <div class="col-sm-4">
                                <div class="form-group ">
                                    <label for="authorizenet_plan_cvv" class="d-block mb-1">{{ __('CVV') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" type="text" placeholder="Enter CVV" id="authorizenet_plan_cvv" name="cvv" maxlength="3" size="3" required>
                                </div>
                            </div>
                            <div class="col-sm-4 form-group" >
                                <label for="authorizenet_plan_month" class="d-block mb-1">{{ __('Expiration') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                <div class=" expiration form-control">
                                    <input type="text" class="" id="authorizenet_plan_month" name="month" placeholder="MM" maxlength="2" size="2" aria-label="{{ __('Expiration') }} {{ __('Month') }}" />
                                    <span>/</span>
                                    <input type="text" class="" id="authorizenet_plan_year" name="year" placeholder="YYYY" maxlength="4" size="4" aria-label="{{ __('Expiration') }} {{ __('Year') }}" />
                                </div>
                            </div>
                            <div class="col-12 w-50 m-auto">
                                <button class="btn btn-primary text-uppercase w-100">{{ __('pay') }}</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </section>
    <script src="{{ asset('public/authorizenet/assets/js/jquery.min.js') }}"></script>
    <script src="{{ asset('public/authorizenet/assets/js/custom.js') }}"></script>
</body>
</html>
