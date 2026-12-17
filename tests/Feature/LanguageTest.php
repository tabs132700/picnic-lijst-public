<?php

namespace Tests\Feature;

use App\Services\Picnic\PicnicClient;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class LanguageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(Settings::class)->set('setup_done', '1');
    }

    private function inEnglish(): void
    {
        $this->withUnencryptedCookie('lang', 'en')->withCredentials();
    }

    public function test_pages_are_dutch_unless_this_device_chose_english(): void
    {
        $this->get('/')->assertSee('lang="nl"', false)->assertSee('Winkelmand')->assertDontSee('id="i18n"', false);

        $this->inEnglish();
        $this->get('/')->assertSee('lang="en"', false)->assertSee('Order lists')->assertDontSee('Bestellijsten</h1>', false)->assertSee('id="i18n"', false);
        $this->get('/setup')->assertSee('Choose two PINs');
        $this->postJson('/lists', ['name' => ''])->assertJsonPath('errors.name.0', 'Give the list a name.');

        $this->withUnencryptedCookie('lang', 'xx')->get('/')->assertSee('lang="nl"', false);
    }

    public function test_dark_mode_is_there_from_the_first_paint(): void
    {
        $this->get('/')->assertDontSee('data-theme', false);
        $this->withUnencryptedCookie('theme', 'dark')->get('/')->assertSee('data-theme="dark"', false);
    }

    public function test_diet_facts_are_translated_after_the_cache(): void
    {
        $this->mock(PicnicClient::class, fn ($mock) => $mock->shouldReceive('productDetails')->andReturn(['images' => [], 'diet' => [
            ['key' => 'halal', 'tone' => 'good', 'title' => 'Halal', 'text' => 'Volgens Picnic: “Halal kip”.'],
            ['key' => 'gelatine', 'tone' => 'good', 'title' => 'Geen gelatine', 'text' => 'Staat niet in de ingrediënten.'],
            ['key' => 'vegan', 'tone' => 'bad', 'title' => 'Niet vegan', 'text' => 'Bevat melk.'],
        ]]));

        $this->getJson('/picnic/products/s1')->assertJsonPath('product.diet.2.text', 'Bevat melk.');
        $this->inEnglish();
        $this->getJson('/picnic/products/s1')
            ->assertJsonPath('product.diet.0.text', 'According to Picnic: “Halal kip”.')
            ->assertJsonPath('product.diet.1.title', 'No gelatine')
            ->assertJsonPath('product.diet.2.text', 'Contains milk.');
    }

    public function test_every_text_in_the_code_has_an_english_version(): void
    {
        $english = json_decode(File::get(lang_path('en.json')), true, flags: JSON_THROW_ON_ERROR);
        $files = [...File::allFiles(app_path()), ...File::allFiles(resource_path('views')), ...File::files(public_path('js')), base_path('bootstrap/app.php')];
        $missing = [];

        foreach ($files as $file) {
            preg_match_all("/\\b(?:__|tr)\\('((?:[^'\\\\]|\\\\.)+)'/u", File::get((string) $file), $plain);
            // Sentences with values, as long as those hold no text of their own.
            preg_match_all('/\btr`([^`]+)`/u', File::get((string) $file), $templates);

            $keys = array_map(fn (string $key) => str_replace("\\'", "'", $key), $plain[1]);
            foreach ($templates[1] as $template) {
                $number = 0;
                $key = preg_replace_callback('/\$\{((?:[^{}]|\{[^{}]*\})*)\}/', function () use (&$number) {
                    return '{'.$number++.'}';
                }, $template);
                if (! str_contains($key, '${')) {
                    $keys[] = str_replace('\n', "\n", $key);
                }
            }

            array_push($missing, ...array_filter($keys, fn (string $key) => ! isset($english[$key]) && ! str_starts_with($key, 'Tekst')));
        }

        $this->assertSame([], array_values(array_unique($missing)));
    }
}
