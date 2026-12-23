{{-- J197 / GAP-662 -- `lang` WAS HARDCODED `en` AND THERE WAS NO `dir`, so an Arabic page
     announced itself as English to every screen reader and to every `:lang()` rule, and laid its
     text out left to right. Both now come from `App\Support\Html\DocumentDirection`, which is the
     single place this repository answers the question (it already held seven different spellings).
     The doctype was already here, so this document was already in standards mode and its box
     sizing does not move. See `tests/Unit/Ui/PaymentDocumentModeTest`. --}}
<!DOCTYPE html>
<html lang="{{ \App\Support\Html\DocumentDirection::lang(null) }}" dir="{{ \App\Support\Html\DocumentDirection::dir(null) }}">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="author" content="cybersource">
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>{{ __('Cybersource Plan Payment') }}</title>
    <meta name="description" content="cybersource">
    <meta name="keywords" content="cybersource">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@100;200;300;400;500;600;700;800;900&display=swap"
        rel="stylesheet">
    <link rel="icon" href="{{ asset('assets/images/cybersource_payment_images/favicon.png') }}">
    <link rel="stylesheet" href="{{ asset('assets/css/style.css')}}">
    <style>
        /* GAP-664 (b). SC 1.4.11, NON-TEXT CONTRAST: the visual boundary of an input needs 3:1
           against its adjacent colour, and the inherited field border measured 1.49:1 (the
           Bootstrap grey, white on either side of it) in Chromium across this page in both
           languages and both appearances.

           THE REPLACEMENT IS THE USER AGENT'S OWN BORDER COLOUR, measured at 4.54:1 on white.
           Four of the nine payment hand-off surfaces already paint exactly that, because their
           stylesheets never style the input border at all -- so matching it makes the set
           consistent rather than introducing a fifth border colour, and it removes the oddity
           where styling the border made the field HARDER to find than not styling it.

           It is declared HERE, in this view's own style block, rather than in
           public/assets/css/style.css: that sheet is the whole merchant panel and carries this
           grey at 22 sites, so editing it is a panel-wide change with a different blast radius.
           The block is after the <link>, so it wins on source order at equal specificity.

           NOTHING THE FORM POSTS CHANGES. A border-color is the one thing on a payment surface
           that is not money. */
        .payment-form .form-control {
            border-color: #767676;
        }

        /* The composite expiry field: the WRAPPER is the `.form-control`, so it carries the
           boundary and the two inner inputs must not draw a second one inside it. */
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
                        <img src="{{ asset('assets/images/cybersource_payment_images/payment-logo.png')}}" alt="payment-logo"
                            loading="lazy" style="width: 80px;">
                    </div>
                    <form class="payment-form" method="post" action="{{ route($callback_url) }}">
                        @csrf
                        <input type="hidden" name="data" value="{{ $data }}">

                        <div class="row">
                            <div class="col-12">
                                <div class="form-group mb-3">
                                    <label for="cybersource_owner_name" class="d-block mb-1">{{ __('Owner Name') }} <span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" id="cybersource_owner_name" type="text" placeholder="{{ __('Name') }}"
                                        value="{{ $name }}" disabled>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="form-group mb-3">
                                    <label for="cybersource_amount" class="d-block mb-1">{{ __('Amount') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <div class="input-group">
                                        <span class="input-group-prepend"><span
                                                class="input-group-text">{{ admin_setting('defult_currancy') ? admin_setting('defult_currancy') : 'USD' }}</span></span>
                                        <input class="form-control" id="cybersource_amount" type="number" placeholder="{{ __('Amount') }}"
                                            value="{{ $price }}" disabled>
                                    </div>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="form-group mb-3">
                                    <label for="cybersource_card_number" class="d-block mb-1">{{ __('Card Number') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" type="text" placeholder="{{ __('Enter Card Number') }}"
                                        id="cybersource_card_number" name="cardNumber" required>
                                    <small
                                        class="form-text text-muted">{{ __('Please enter a 16-digit card number.') }}</small>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="form-group ">
                                    <label for="cybersource_cvv" class="d-block mb-1">{{ __('CVV') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" type="text" placeholder="{{ __('Enter CVV') }}" id="cybersource_cvv" name="cvv"
                                        maxlength="3" size="3" required>
                                </div>
                            </div>
                            <div class="col-6 form-group">
                                <label for="cybersource_month" class="d-block mb-1">{{ __('Expiration') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                <div class=" expiration form-control">
                                    <input type="text" class="" id="cybersource_month" name="month" placeholder="MM" maxlength="2"
                                        size="2" aria-label="{{ __('Expiration') }} {{ __('Month') }}" />
                                    <span>/</span>
                                    <input type="text" class="" id="cybersource_year" name="year" placeholder="YYYY"
                                        maxlength="4" size="4" aria-label="{{ __('Expiration') }} {{ __('Year') }}" />
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="form-group mb-3">
                                    <label for="cybersource_first_name" class="d-block mb-1">{{ __('First Name') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" type="text" placeholder="{{ __('Enter First Name') }}"
                                        id="cybersource_first_name" name="first_name" required>

                                </div>
                            </div>
                            <div class="col-6">
                                <div class="form-group mb-3">
                                    <label for="cybersource_last_name" class="d-block mb-1">{{ __('Last Name') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" type="text" placeholder="{{ __('Enter Last Name') }}"
                                        id="cybersource_last_name" name="last_name" required>

                                </div>
                            </div>
                            <div class="col-12">
                                <div class="form-group mb-3">
                                    <label for="cybersource_address" class="d-block mb-1">{{ __('Address') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" type="text" placeholder="{{ __('Enter Address') }}"
                                        id="cybersource_address" name="address" required>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="form-group mb-3">
                                    <label for="cybersource_locality" class="d-block mb-1">{{ __('Locality') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" type="text" placeholder="{{ __('Enter City') }}"
                                        id="cybersource_locality" name="locality" required>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="form-group mb-3">
                                    <label for="cybersource_administrativearea" class="d-block mb-1">{{ __('AdministrativeArea') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" type="text" placeholder="{{ __('Enter State') }}"
                                        id="cybersource_administrativearea" name="administrativearea" required>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="form-group mb-3">
                                    <label for="cybersource_postalcode" class="d-block mb-1">{{ __('PostalCode') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" type="text" placeholder=" Enter Postalcode"
                                        id="cybersource_postalcode" name="postalcode" required>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="form-group mb-3">
                                    <label for="cybersource_country" class="d-block mb-1">{{ __('Country') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" type="text" placeholder="{{ __('Enter Country') }}"
                                        id="cybersource_country" name="country" required>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="form-group mb-3">
                                    <label for="cybersource_phone_no" class="d-block mb-1">{{ __('Phone No') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" type="number" placeholder="{{ __('Enter Phone No') }}"
                                        id="cybersource_phone_no" name="phone_no" required>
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
    <script src="{{ asset('js/jquery-3.6.0.min.js')}}"></script>
    <script type="text/javascript">
        $(document).ready(function() {
            /*********  Multi-level accordion nav  ********/
            $('.acnav-label').click(function() {
                var label = $(this);
                var parent = label.parent('.has-children');
                var list = label.siblings('.acnav-list');
                if (parent.hasClass('is-open')) {
                    list.slideUp('fast');
                    parent.removeClass('is-open');
                } else {
                    list.slideDown('fast');
                    parent.addClass('is-open');
                }
            });

            /******  Nice Select  ******/
            // $('select').niceSelect();

            document.addEventListener('DOMContentLoaded', function() {
                // Find the form and the card number input
                var form = document.getElementById(
                'authorizenetForm'); // Replace 'yourFormId' with the actual ID of your form
                var cardNumberInput = form.querySelector('input[name="cardNumber"]');

                // Add an event listener to the form for the 'submit' event
                form.addEventListener('submit', function(event) {
                    // Perform your custom validation
                    if (!validateCardNumber(cardNumberInput.value)) {
                        // Prevent the form submission if validation fails
                        event.preventDefault();
                        alert('Please enter a valid 16-digit card number.');
                    }
                });

                // Custom validation function for card number
                function validateCardNumber(cardNumber) {
                    var cardNumberRegex = /^\d{16}$/;
                    return cardNumberRegex.test(cardNumber);
                }
            });

        });
    </script>
</body>

</html>
