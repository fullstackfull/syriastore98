<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * R06 -- SAVING THE TRANSLATION PAGE KEEPS THE WORDS THAT WERE NOT SENT.
 *
 * The page has one field for each word, more than 8,000 of them, and PHP drops every field after `max_input_vars` (1,000
 * by default). The handler wrote what arrived in place of the file, so one press of Save removed most of the Arabic of
 * every store. It is the operator's page, and the file is shared by the whole platform.
 */
class TranslationsAreNotLostOnSaveTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LANGUAGE = 'zz-r06';

    private string $file;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = resource_path('lang/' . self::LANGUAGE . '.json');
        $this->removeTheLanguage();

        $this->operator = $this->makePlatformAdmin();
        $this->satisfyUpdaterGate();
        $this->grantPermission($this->operator, 'Create Language');
    }

    protected function tearDown(): void
    {
        $this->removeTheLanguage();

        parent::tearDown();
    }

    public function test_the_words_that_were_not_sent_are_kept(): void
    {
        $this->write(['Cart' => 'السلة', 'Order' => 'طلب', 'Pay' => 'ادفع']);

        $this->save(['Order' => 'الطلب', 'New' => 'جديد'])->assertSessionHas('success');

        $this->assertSame(['Cart' => 'السلة', 'Order' => 'الطلب', 'Pay' => 'ادفع', 'New' => 'جديد'], $this->words());
    }

    public function test_a_word_whose_key_is_a_number_keeps_its_key(): void
    {
        $this->write(['404' => 'غير موجود', 'Cart' => 'السلة']);

        $this->save(['404' => 'الصفحة غير موجودة'])->assertSessionHas('success');

        $this->assertSame([404 => 'الصفحة غير موجودة', 'Cart' => 'السلة'], $this->words());
    }

    public function test_the_first_save_of_a_language_makes_its_file(): void
    {
        $this->save(['Cart' => 'السلة'])->assertSessionHas('success');

        $this->assertSame(['Cart' => 'السلة'], $this->words());
        $this->assertStringContainsString('السلة', (string) file_get_contents($this->file), 'The words are stored readable.');
    }

    public function test_a_file_that_cannot_be_read_is_left_as_it_is(): void
    {
        file_put_contents($this->file, '{"Cart": "السلة"');

        $this->save(['Order' => 'طلب'])->assertSessionHas('error');

        $this->assertSame('{"Cart": "السلة"', file_get_contents($this->file));
    }

    public function test_an_account_without_the_permission_changes_nothing(): void
    {
        $this->write(['Cart' => 'السلة']);

        $merchant = $this->makeMerchant();
        $this->actingAs($merchant)->post('/store-language-data/' . self::LANGUAGE, ['label' => ['Cart' => 'x']])
            ->assertSessionHas('error');

        $this->assertSame(['Cart' => 'السلة'], $this->words());
    }

    /** @param array<string|int, string> $words */
    private function save(array $words): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->operator)->post('/store-language-data/' . self::LANGUAGE, ['label' => $words]);
    }

    /** @param array<string|int, string> $words */
    private function write(array $words): void
    {
        file_put_contents($this->file, json_encode($words, JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string|int, string> */
    private function words(): array
    {
        return json_decode((string) file_get_contents($this->file), true);
    }

    private function removeTheLanguage(): void
    {
        @unlink($this->file);
        @rmdir(resource_path('lang/' . self::LANGUAGE));
    }
}
