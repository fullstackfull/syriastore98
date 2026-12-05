<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ZidProcessEvents extends Command
{
    protected $signature = 'zid:process-events';
    protected $description = 'Save Zid order events into zid_orders and create Delivery Syria parcels';

    // أسماء المحافظات كما هي في Delivery Syria، وكل الكلمات اللي ممكن تجي من زد
    // ريف دمشق لازم يكون قبل دمشق
    private array $governorates = [
        'Rif Dimashq' => ['ريف دمشق', 'rif dimashq', 'rif damascus', 'damascus countryside'],
        'Damascus'    => ['دمشق', 'damascus'],
        'Aleppo'      => ['حلب', 'aleppo'],
        'Homs'        => ['حمص', 'homs'],
        'Hama'        => ['حماة', 'حماه', 'hama'],
        'Latakia'     => ['اللاذقية', 'اللاذقيه', 'latakia', 'lattakia'],
        'Tartus'      => ['طرطوس', 'tartus', 'tartous'],
        'Idlib'       => ['إدلب', 'ادلب', 'idlib'],
        'Deir ez-Zor' => ['دير الزور', 'deir ez-zor', 'deir ezzor', 'deir al-zor', 'deir ez zor'],
        'Raqqa'       => ['الرقة', 'الرقه', 'raqqa'],
        'Al-Hasakah'  => ['الحسكة', 'الحسكه', 'hasakah', 'hasaka'],
        'Daraa'       => ['درعا', 'daraa', 'deraa'],
        'As-Suwayda'  => ['السويداء', 'suwayda', 'sweida'],
        'Quneitra'    => ['القنيطرة', 'القنيطره', 'quneitra'],
    ];

    public function handle(): void
    {
        $saved = $this->saveNewEvents();
        $sent  = $this->sendPendingOrders();

        $this->info("Events saved: $saved | Parcels tried: $sent");
    }

    // 1) الأحداث الجديدة من زد ← جدول zid_orders
    private function saveNewEvents(): int
    {
        $events = DB::table('zid_events')->whereNull('processed_at')->orderBy('id')->limit(200)->get();

        foreach ($events as $e) {
            try {
                $o = json_decode($e->payload, true) ?: [];

                if (isset($o['id'], $o['order_status'])) {
                    $this->saveOrder($o);
                }

                DB::table('zid_events')->where('id', $e->id)->update(['processed_at' => now()]);
            } catch (\Throwable $ex) {
                Log::error('Zid event failed', ['event_id' => $e->id, 'error' => $ex->getMessage()]);
            }
        }

        return $events->count();
    }

    private function saveOrder(array $o): void
    {
        $parts = [
            data_get($o, 'shipping.address.formatted_address'),
            data_get($o, 'shipping.address.district'),
            data_get($o, 'shipping.address.street'),
            data_get($o, 'shipping.address.short_address'),
        ];
        $parts = array_filter($parts, fn ($p) => is_string($p) && trim($p) !== '' && strtoupper(trim($p)) !== 'N/A');
        $address = implode(' - ', array_unique(array_map('trim', $parts)));

        $data = [
            'store_id'        => (string) data_get($o, 'store_id'),
            'customer_name'   => data_get($o, 'consignee.name') ?: data_get($o, 'customer.name'),
            'customer_mobile' => data_get($o, 'consignee.mobile') ?: data_get($o, 'customer.mobile'),
            'city'            => data_get($o, 'shipping.address.city.name'),
            'address'         => $address,
            'total'           => data_get($o, 'order_total'),
            'payment_method'  => data_get($o, 'payment.method.code') ?: data_get($o, 'payment.method.name'),
            'status_code'     => strtolower((string) data_get($o, 'order_status.code')),
            'raw'             => json_encode($o, JSON_UNESCAPED_UNICODE),
            'updated_at'      => now(),
        ];

        /*
         * `CHAN-001`..`CHAN-004` OBLIGATION 2 -- «مزامنة ثنائية محكومة مع ملكية واضحة للبيانات.»
         *
         * The ownership rule, applied where the channel writes a row the platform also writes. The
         * rule was already HERE, as the shape of the array above plus a comment on the update
         * saying it does not touch the parcel state; it is now stated in one place
         * (`ChannelDataOwnership::PLATFORM_ONLY`) where a reader can find it and a test can check
         * it in both directions.
         *
         * `filterPlatformOwned()` and not the tenant-keyed `filterInbound()`, deliberately:
         * `zid_orders.store_id` is ZID's own identifier and `zid_stores` links it to a Delivery
         * Syria account rather than to a tenant, so there is no column here to key an authority
         * lookup on -- the reading `ChannelOrderConflicts` records and the reason the two
         * `/zid/{storeId}/...` routes are operator-only (P1-SEC-18 F7). The parcel bookkeeping is
         * absolutely the platform's, which needs no setting and no store.
         *
         * BEHAVIOUR TODAY IS UNCHANGED: `$data` above carries no parcel column, so nothing is
         * dropped. What this stops is a mapping that GROWS one -- measured by adding
         * `'parcel_status' => data_get($o, 'order_status.code')` above, which the filter removes
         * and which without it resets a dispatched parcel to `pending` and re-dispatches it
         * (`ChannelOrderConflicts`'s C1, with the order total as COD).
         */
        $data = (new \App\Support\Channels\ChannelDataOwnership(DB::connection()))
            ->filterPlatformOwned('zid_orders', $data);

        /*
         * THE ID, NOT A BOOLEAN -- and the shape is deliberate rather than tidier.
         *
         * This read used to be `->exists()`, and the ledger write below then needed the row's id,
         * which an added `->value('id')` would have supplied. That ADDED a raw entry point, and
         * `RawQueryTenancyInventoryTest` said so: `['app' => 288]` -> 289, with `zid_orders`'
         * per-table pair moving 11/9 -> 12/10. Three censuses for one query that was asking a
         * question this one already answers. Fetching the id instead keeps the statement COUNT
         * unchanged, costs nothing, and is one query rather than two.
         *
         * `!== null` and not a truthiness test: an id is never 0, but reading a primary key as a
         * boolean is the habit that makes `0` and "absent" the same answer somewhere else.
         */
        $existingId = DB::table('zid_orders')->where('zid_order_id', $o['id'])->value('id');

        if ($existingId !== null) {
            // تحديث بيانات الطلب بدون لمس حالة الطرد
            DB::table('zid_orders')->where('zid_order_id', $o['id'])->update($data);
            $localId = (int) $existingId;
        } else {
            $localId = (int) DB::table('zid_orders')->insertGetId($data + [
                'zid_order_id'  => $o['id'],
                'parcel_status' => 'pending',
                'created_at'    => now(),
            ]);
        }

        $this->recordExternalImport($o, (string) ($data['store_id'] ?? ''), $localId);
    }

    /**
     * `CHAN-001`..`CHAN-004` OBLIGATION 4 -- «استيراد الطلبات الخارجية دون تكرار.»
     *
     * RECORDS the import in the cross-channel ledger. It DECIDES NOTHING: the duplicate question is
     * answered six lines above by `zid_orders.zid_order_id`'s own UNIQUE index, and two mechanisms
     * that could disagree about whether an order is new would need a reconciler -- the parallel
     * engine `ARCH-002` («عدم تكرار محركات ... الطلبات ...») and `EX-002` forbid.
     * `ZidExternalOrderImportTest::test_the_ledger_does_not_decide_whether_a_zid_order_is_new`
     * empties the ledger and re-runs the same event to assert that separation, rather than leaving
     * it to this comment.
     *
     * `store_id` IS LEFT NULL ON PURPOSE. The second argument is ZID's own store identifier and
     * goes in `channel_store_id`; `zid_stores` links it to a Delivery Syria account rather than to a
     * StoreSyria tenant, so there IS no tenant to record (`ChannelOrderConflicts`'s header; the
     * reason the two `/zid/{storeId}/...` routes are operator-only, P1-SEC-18 F7). The ledger's
     * merchant-scoped reader shows nothing for such a row, which is the control.
     *
     * ISOLATED, WHICH IS OBLIGATION 5 («عزل التكاملات غير الجاهزة حتى لا توقف المتجر») APPLIED TO A
     * TABLE THAT MAY NOT EXIST. The migration is development-and-test only, so in production the
     * ledger is absent and `available()` answers false; and a database error here must not lose an
     * order that has already been written. So nothing propagates: `ZidExternalOrderImportTest::
     * test_a_ledger_failure_does_not_stop_an_order_import` drops the table mid-run and asserts the
     * order still arrives.
     */
    private function recordExternalImport(array $o, string $channelStoreId, int $localId): void
    {
        try {
            $ledger = new \App\Support\Channels\ExternalOrderImport(DB::connection());

            if (! $ledger->available()) {
                return;
            }

            $externalId = (string) $o['id'];

            $ledger->claim('zid', $channelStoreId, $externalId);

            if ($localId > 0) {
                $ledger->linkTo('zid', $channelStoreId, $externalId, 'zid_orders', $localId);
            }
        } catch (\Throwable $ex) {
            Log::warning('a channel order import was not recorded in the ledger', [
                'channel'     => 'zid',
                'external_id' => $o['id'] ?? null,
                'error'       => $ex->getMessage(),
            ]);
        }
    }

    // 2) الطلبات اللي لسا ما إلها طرد ← Delivery Syria
    private function sendPendingOrders(): int
    {
        $orders = DB::table('zid_orders')
            ->where('parcel_status', 'pending')
            ->where('attempts', '<', 5)
            ->orderBy('id')
            ->limit(50)
            ->get();

        foreach ($orders as $order) {
            $this->sendOrder($order);
        }

        return $orders->count();
    }

    private function sendOrder(object $order): void
    {
        if (in_array($order->status_code, ['cancelled', 'canceled', 'refunded', 'voided', 'failed', 'expired'])) {
            $this->markFailed($order, 'الطلب ملغي أو غير مدفوع في زد، ما انعمل طرد');
            return;
        }

        $store = DB::table('zid_stores')->where('store_id', $order->store_id)->first();
        if (! $store || ! $store->ds_secret) {
            $this->markFailed($order, 'المتجر غير مربوط بحساب Delivery Syria');
            return;
        }

        $o = json_decode($order->raw, true) ?: [];

        $governorate = $this->findGovernorate((string) $order->city)
            ?? $this->findGovernorate((string) $order->address)
            ?? $this->findGovernorate((string) json_encode(data_get($o, 'shipping'), JSON_UNESCAPED_UNICODE));
        if (! $governorate) {
            $this->markFailed($order, 'المحافظة غير معروفة: ' . $order->city);
            return;
        }

        $weightKg = max(1, round(((float) data_get($o, 'weight', 0)) / 1000, 2));
        $cod = data_get($o, 'payment_status') === 'paid' ? 0 : (float) $order->total;

        try {
            $response = Http::withToken(Crypt::decryptString($store->ds_secret))
                ->withHeaders(['X-Platform' => 'storesyria'])
                ->acceptJson()
                ->timeout(30)
                ->post(config('services.deliverysyria.url') . '/api/parcel/create-with-security', [
                    'Governorate'      => $governorate,
                    'weight'           => $weightKg,
                    'customer_name'    => Str::limit($order->customer_name ?: 'عميل زد', 180, ''),
                    'customer_phone'   => Str::limit((string) $order->customer_mobile, 180, ''),
                    'customer_address' => Str::limit($order->address ?: $order->city, 180, ''),
                    'invoice_no'       => 'ZID-' . $order->zid_order_id,
                    'cod_amount2'      => $cod,
                    'selling_price'    => (float) $order->total,
                    'note'             => Str::limit((string) data_get($o, 'customer_note'), 180, ''),
                ]);
        } catch (\Throwable $ex) {
            // مشكلة اتصال: منجرّب مرة تانية بالدقيقة الجاية
            DB::table('zid_orders')->where('id', $order->id)->update([
                'attempts'     => $order->attempts + 1,
                'parcel_error' => 'اتصال: ' . Str::limit($ex->getMessage(), 250),
                'updated_at'   => now(),
            ]);
            return;
        }

        if ($response->successful() && $response->json('success')) {
            DB::table('zid_orders')->where('id', $order->id)->update([
                'parcel_status'   => 'sent',
                'parcel_tracking' => $response->json('tracking_number'),
                'parcel_error'    => $response->json('wallet_status') === 'pending_payment' ? 'رصيد المحفظة غير كافٍ، الطرد بانتظار الشحن' : null,
                'attempts'        => $order->attempts + 1,
                'updated_at'      => now(),
            ]);
            return;
        }

        if ($response->status() === 409) {
            // الطرد موجود من قبل بنفس رقم الطلب
            DB::table('zid_orders')->where('id', $order->id)->update([
                'parcel_status' => 'sent',
                'parcel_error'  => 'الطرد موجود مسبقاً',
                'attempts'      => $order->attempts + 1,
                'updated_at'    => now(),
            ]);
            return;
        }

        $message = (string) $response->json('message');
        $errors  = $response->json('errors');
        if ($errors) {
            $message .= ' ' . json_encode($errors, JSON_UNESCAPED_UNICODE);
        }

        if ($response->serverError()) {
            // خطأ مؤقت بـ Delivery Syria: منجرّب مرة تانية
            DB::table('zid_orders')->where('id', $order->id)->update([
                'attempts'     => $order->attempts + 1,
                'parcel_error' => Str::limit('HTTP ' . $response->status() . ': ' . $message, 500),
                'updated_at'   => now(),
            ]);
            return;
        }

        $this->markFailed($order, 'HTTP ' . $response->status() . ': ' . $message);
    }

    private function findGovernorate(string $text): ?string
    {
        $text = mb_strtolower($text);

        foreach ($this->governorates as $name => $words) {
            foreach ($words as $word) {
                if (str_contains($text, mb_strtolower($word))) {
                    return $name;
                }
            }
        }

        return null;
    }

    private function markFailed(object $order, string $reason): void
    {
        DB::table('zid_orders')->where('id', $order->id)->update([
            'parcel_status' => 'failed',
            'parcel_error'  => Str::limit($reason, 500),
            'attempts'      => $order->attempts + 1,
            'updated_at'    => now(),
        ]);
    }
}