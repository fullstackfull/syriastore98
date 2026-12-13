<?php

namespace Tests\Feature\Analytics;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

final class ZzProbeOperatorArabicTest extends SecurityTestCase
{
    use RefreshDatabase;

    public function test_probe(): void
    {
        $operator = $this->makePlatformAdmin();
        app()->setLocale('ar');
        $html = $this->actingAs($operator->fresh())->get('/platform/analytics')->getContent();
        fwrite(STDERR, "\nLOCALE AFTER: ".app()->getLocale()."\n");
        foreach ([
            'طلبات ما زالت تنتظر الدفع',
            'قيمة الطلبات الملغاة',
            'الشحن والضريبة المُحصَّلان',
            'خصومات الكوبونات الممنوحة',
            'Orders still awaiting payment',
            'Value of cancelled orders',
        ] as $s) {
            fwrite(STDERR, (str_contains($html, $s) ? 'YES  ' : 'no   ').$s."\n");
        }
        $this->assertTrue(true);
    }
}
