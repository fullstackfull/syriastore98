@extends('layouts.app')

@section('page-title')
    {{ __('Sales channels') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Sales channels') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        THE SCREEN AN ENVIRONMENT WITHOUT THE CHANNEL TABLES GETS.

        `2026_12_02_000100_create_sales_channel_tables` is development-and-test only, exactly as
        `product_warehouse_stock` and the GATE F tables are: whether it runs against production is
        the owner's decision and not a property of a migration file. `ChannelCatalogue::available()`
        answers false where the tables are absent, so every engine is already a no-op there.

        A STATED SCREEN RATHER THAN AN EMPTY LIST. An empty channel list in an environment that
        CANNOT hold a channel is a lie the merchant would act on -- they would add one, the write
        would refuse, and nothing would say why. This says why.
    --}}

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h2 class="h5 mb-2">{{ __('Sales channels') }}</h2>

                <x-ss.empty :title="__('Sales channels are not available in this environment')"
                            :body="__('The channel tables have not been installed here yet. Nothing you have set up is lost; the screen appears once they are.')" />

                <span class="d-none" data-ss-marker="ss-channel-unavailable">ss-channel-unavailable</span>
            </x-ss.card>
        </div>
    </div>
@endsection
