<?php

namespace Tests\Feature\Security;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;

/**
 * The text sanitiser (`XSS` middleware) writes the cleaned form back into the request. It used to write the uploaded
 * files back with it, and Laravel refuses a request that holds one name both as a text field and as a file: every
 * checked upload behind the middleware answered "failed to upload".
 */
class TextSanitiserLeavesUploadsAloneTest extends SecurityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::post('/__upload-probe', function (Request $request) {
            $request->validate(['photo' => 'required|image', 'rows.0.photo' => 'required|image']);

            return response()->json([
                'text' => $request->input(),
                'photo' => $request->photo->getClientOriginalName(),
                'nested' => $request->file('rows.0.photo')->getClientOriginalName(),
            ]);
        })->middleware('xss');
    }

    public function test_an_upload_passes_and_stays_out_of_the_text_fields(): void
    {
        $answer = $this->postJson('/__upload-probe', [
            'title' => 'an alert title',
            'photo' => UploadedFile::fake()->image('a.png'),
            'rows' => [['label' => 'one', 'photo' => UploadedFile::fake()->image('b.png')]],
        ])->assertOk();

        $this->assertSame('a.png', $answer->json('photo'));
        $this->assertSame('b.png', $answer->json('nested'));
        $this->assertSame(['title' => 'an  title', 'rows' => [['label' => 'one']]], $answer->json('text'),
            'The text is still cleaned, and holds no file.');
    }
}
