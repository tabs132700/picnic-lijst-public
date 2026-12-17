<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PicnicImageTest extends TestCase
{
    public function test_several_photos_are_put_on_disk_in_one_go(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('picnic-images/known-medium.png', 'old');
        $recipe = str_repeat('a1', 32);
        Http::fake([
            '*/broken/*' => Http::response('', 404),
            '*/recipes/*' => Http::response('recipe', 200, ['Content-Type' => 'image/webp']),
            '*' => Http::response('photo', 200, ['Content-Type' => 'image/png']),
        ]);

        $this->postJson('/picnic/images', ['products' => ['known', '12345', 'broken'], 'recipes' => [$recipe]])->assertNoContent();

        Http::assertSentCount(3);
        $this->assertSame('photo', Storage::disk('local')->get('picnic-images/12345-medium.png'));
        $this->assertSame('recipe', Storage::disk('local')->get("picnic-images/recipe-{$recipe}-medium.webp"));
        Storage::disk('local')->assertMissing('picnic-images/broken-medium.png');
        $this->get('/picnic/images/12345')->assertOk()->assertContent('photo');
        Http::assertSentCount(3);
    }

    public function test_odd_or_too_many_ids_are_refused(): void
    {
        Http::fake();
        $this->postJson('/picnic/images', ['products' => ['../x']])->assertStatus(422);
        $this->postJson('/picnic/images', ['products' => array_fill(0, 13, 'a')])->assertStatus(422);
        Http::assertNothingSent();
    }
}
