<?php

/*
|--------------------------------------------------------------------------
| ANA-009 / D2 — trend, anomaly and forecasting. ONE PLATFORM KEY, UNSET.
|--------------------------------------------------------------------------
|
| The owner's ruling `D2`, 2026-12-02:
|
|   "Preserve the original alerting, trend, anomaly and forecasting scope.
|    Build configurable infrastructure and truthful indicators. Do not
|    invent unsupported forecasts, business thresholds or default
|    recipients. Keep outbound delivery disabled until approved
|    configuration exists."
|
| ALMOST ALL OF THAT CONFIGURATION IS NOT HERE, AND THAT IS THE DESIGN.
| What counts as a significant change, how many earlier periods are
| "normal" and how far from normal is unusual are judgements about ONE
| merchant's business, so they are per-store `settings` rows -- the same
| mechanism `MetricThreshold` already uses for `ANA-009`'s floor half, with
| no new table and no migration. A platform-wide value for any of them
| would be exactly the invented business threshold `D2` forbids: one number
| standing in for every store's idea of a quiet week. They are named by
| `App\Support\Analytics\MetricMovement::SETTINGS`.
|
| WHICH LEAVES THE ONE DECISION THAT IS NOT A MERCHANT'S: which forecasting
| models exist at all.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | The forecasting model to use
    |--------------------------------------------------------------------------
    |
    | NULL, AND NAMING ONE HERE WOULD STILL PRODUCE NO FORECAST.
    |
    | `MetricMovement::MODELS` is an EMPTY array: this product implements no
    | forecasting model, deliberately. A forecast asserts something about a
    | future that has not happened, so a model chosen by engineering would be a
    | prediction the business never agreed to make -- and a merchant cannot tell
    | a forecast they commissioned from one that arrived with an upgrade.
    |
    | So this key exists to be ANSWERED, not to be a switch: a name that is not
    | in `MODELS` leaves the reading `NOT_SUPPORTED`, and the merchant-facing
    | explanation names the model that was asked for, so an operator who set it
    | learns why nothing happened rather than assuming the key was ignored.
    |
    | THE READING CAN NEVER CARRY A FIGURE. `MetricMovementReading` refuses a
    | value on any state but `COMPUTED`, in its constructor, so there is no path
    | by which a number reaches a screen as a forecast.
    */
    'forecast_model' => env('ANALYTICS_FORECAST_MODEL'),

];
