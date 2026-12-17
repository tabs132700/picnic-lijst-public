<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PicnicProductDetailsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['picnic.username' => 'test@example.com', 'picnic.password' => 'secret']);
        Http::preventStrayRequests();
    }

    /** A small page with the same containers as the real one, including other (halal, vegan) products. */
    private function details(array $ingredients = [], array $allergies = [], array $highlights = [], string $name = 'Snoep'): array
    {
        $text = fn (string $t) => ['type' => 'RICH_TEXT', 'markdown' => $t];
        $stack = fn (array $texts) => ['type' => 'STACK', 'children' => array_map($text, $texts)];
        $pml = fn (string $id, array $component) => ['type' => 'PML', 'id' => $id, 'pml' => ['component' => $component]];
        $item = fn (string $title, array $body) => ['header' => ['child' => $text("**{$title}**")], 'body' => ['child' => $body]];

        Http::fake([
            '*/user/login' => Http::response([], 200, ['x-picnic-auth' => 'token-1']),
            '*/pages/product-details-page-root*' => Http::response(['children' => [
                ['textType' => 'HEADER1', 'markdown' => $name],
                ['type' => 'PRICE', 'price' => 169],
                ['id' => 'main-image_0', 'analytics' => ['contexts' => [['data' => ['image_id' => 'abc123']]]]],
                $pml('product-page-highlights', $stack($highlights)),
                $pml('product-page-allergies', $stack($allergies)),
                $pml('accordion-list', ['type' => 'ACCORDION', 'items' => [
                    ...($ingredients ? [$item('Ingrediënten', $stack($ingredients))] : []),
                    $item('Voedingswaarde', ['type' => 'STACK', 'children' => [
                        $stack(['Per 100 g']), $stack(['Energie', '1.470 kJ /']), $stack(['kcal', '351 kcal']), $stack(['Vet', '0,5g']),
                    ]]),
                    $item('Extra informatie', $stack(["**Land van herkomst**\nDuitsland"])),
                ]]),
                $pml('alternatives-container', $stack(['Kipfilet halal', 'Vegan snoep', 'Ingrediënten: varken'])),
            ]]),
        ]);

        return $this->getJson('/picnic/products/s1')->assertOk()->json('product');
    }

    private function diet(array $product): array
    {
        return array_column($product['diet'], 'tone', 'key');
    }

    public function test_it_returns_the_products_own_information(): void
    {
        $product = $this->details(
            ['Ingrediënten: Suiker, gelatine, aroma. Kan MELK, TARWE bevatten.'],
            ['Bevat mogelijk', 'Gluten, Melk'],
            ['**Zacht** met een #(GREEN1)vleugje#(GREEN1) zout'],
        );

        $this->assertSame('Suiker, gelatine, aroma. Kan MELK, TARWE bevatten.', $product['ingredients']);
        $this->assertSame([[], ['Gluten', 'Melk']], [$product['contains'], $product['may_contain']]);
        $this->assertSame(['Zacht met een vleugje zout'], $product['highlights']);
        $this->assertSame('Per 100 g', $product['nutrition_basis']);
        $this->assertSame([['label' => 'Energie', 'value' => '1.470 kJ / 351 kcal'], ['label' => 'Vet', 'value' => '0,5g']], $product['nutrition']);
        $this->assertSame([['title' => 'Land van herkomst', 'text' => 'Duitsland']], $product['sections']);
        $this->assertStringEndsWith('/picnic/images/abc123?size=large', $product['images'][0]['large']);
        $this->assertSame(['halal' => 'unknown', 'gelatine' => 'bad', 'vegan' => 'bad'], $this->diet($product));
    }

    public function test_other_products_and_trace_warnings_do_not_decide_anything(): void
    {
        $product = $this->details(['Suiker, aroma. Kan MELK bevatten. Kan sporen bevatten van honing en gelatine.'], ['Bevat mogelijk', 'Melk'], ['Meer __Vegan__ >']);

        $this->assertSame(['halal' => 'unknown', 'gelatine' => 'good', 'vegan' => 'unknown'], $this->diet($product));
    }

    public function test_claims_by_picnic_are_used(): void
    {
        $product = $this->details(['Erwten, kokosmelk, cacaoboter, melkzuur'], [], ['Volledig **halal**', '100% vegan']);

        $this->assertSame(['halal' => 'good', 'gelatine' => 'good', 'vegan' => 'good'], $this->diet($product));
    }

    public function test_ingredients_outweigh_claims(): void
    {
        $product = $this->details(['Varkensvlees, zout'], ['Bevat', 'Melk'], ['Halal', 'Vegan']);

        $this->assertSame(['halal' => 'bad', 'gelatine' => 'good', 'vegan' => 'bad'], $this->diet($product));
    }

    public function test_missing_ingredients_and_negative_claims_stay_unknown(): void
    {
        $product = $this->details([], [], ['Niet halal', 'Niet vegan']);

        $this->assertSame(['halal' => 'unknown', 'gelatine' => 'unknown', 'vegan' => 'unknown'], $this->diet($product));
    }

    public function test_an_unreadable_page_gives_a_clear_message(): void
    {
        Http::fake([
            '*/user/login' => Http::response([], 200, ['x-picnic-auth' => 'token-1']),
            '*/pages/product-details-page-root*' => Http::response(['children' => []]),
        ]);

        $this->getJson('/picnic/products/s1')->assertNotFound()->assertJsonPath('message', 'Picnic geeft geen informatie over dit product.');
        $this->getJson('/picnic/products/not-an-id')->assertNotFound();
    }
}
