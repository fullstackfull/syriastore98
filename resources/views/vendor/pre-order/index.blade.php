{{--
    A PUBLISHED OVERRIDE OF THE PRE-ORDER MODULE'S GENERATOR STUB, BECAUSE THE VENDOR'S COPY IS AN
    HTTP 500.
    =============================================================================================

    WHAT WAS BROKEN. `packages/workdo/PreOrder/src/resources/views/index.blade.php` -- the
    `module:make` boilerplate, whose entire body is a "Hello World" heading and the line
    "This view is loaded from module: preorder" -- extends a layout in the namespace `preorder`.
    The module registers its views as `pre-order` (hyphenated), and no view root contains a
    `layouts/master` for it either, so rendering it throws
    `InvalidArgumentException: View [preorder::layouts.master] not found`.

    IT IS REACHABLE. `PreOrderSettingController::index()` returns `pre-order::index`, and
    `Route::resource('preordersetting', ...)` in the module's own `routes/web.php` routes GET
    `preordersetting` to it. Measured 2026-12-04: NOTHING IN THE PRODUCT LINKS TO IT -- the Pre-Order
    screens link `preordersetting.create`, `.edit`, `.store`, `.update` and `.destroy`, and the real
    settings list is `PreOrderController` rendering `pre-order::setting.index` -- so a merchant
    reaches this only by typing the URL, behind `auth` and the module's own gate. That is why the
    severity recorded for it is LOW and not a release blocker.

    WHY AN OVERRIDE AND NOT A `preorder` ALIAS. Registering `preorder` as a second name for the same
    directory would make the stub resolve its layout -- except there is no `layouts/master` in the
    module to resolve, so the page would still be a 500. The alias would also create a second
    spelling for every view in the module, which is a worse thing to leave behind than a 500 on an
    unlinked route. Laravel's `ServiceProvider::loadViewsFrom()` adds `<view path>/vendor/<namespace>`
    BEFORE the package's own directory (read in `vendor/laravel/framework`), so this file wins over
    the vendored one with nothing under `packages/workdo/` edited. It is the same vehicle
    `P1-SEC-75` used for `resources/views/vendor/marketing/appointments/index.blade.php`.

    WHAT IT DELIBERATELY DOES NOT DO. It does not invent a Pre-Order settings screen. The vendor's
    stub carries no product content, and writing one here would be inventing scope on a route the
    product does not link. It extends the merchant layout -- `layouts/app.blade.php`, which
    `@yield`s `content` -- and says plainly where the real screen is, in translatable strings.

    PINNED BY `Tests\Unit\Ui\StorefrontIncludedViewsResolveTest`.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Pre Order') }}
@endsection

@section('content')
    <div class="row">
        <div class="col-12">
            <div class="card">
                <div class="card-body">
                    <p class="mb-0">
                        {{ __('Pre-order settings are managed from the Pre Order screen.') }}
                    </p>
                </div>
            </div>
        </div>
    </div>
@endsection
