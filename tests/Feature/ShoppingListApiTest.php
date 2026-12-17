<?php

namespace Tests\Feature;

use App\Models\ShoppingList;
use App\Models\ShoppingListItem;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShoppingListApiTest extends TestCase
{
    use RefreshDatabase;

    private const IMAGE_ID = 'cc33dd44ee55ff66aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44ee55ff66';

    protected function setUp(): void
    {
        parent::setUp();

        // List endpoints must never talk to Picnic.
        Http::preventStrayRequests();
        Http::fake();
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();

        parent::tearDown();
    }

    private function product(array $overrides = []): array
    {
        return [
            'picnic_product_id' => 's1016222',
            'name' => 'Picnic aromatico filterkoffie',
            'price_cents' => 799,
            'unit_quantity' => '500 gram',
            'image_id' => self::IMAGE_ID,
            ...$overrides,
        ];
    }

    public function test_page_renders(): void
    {
        app(Settings::class)->set('setup_done', '1');
        $this->get('/')->assertOk()->assertSee('Lijst bewaren')->assertSee('Bestellijst');
    }

    public function test_create_rename_list_and_delete_with_cascade(): void
    {
        $id = $this->postJson('/lists', ['name' => '  Weekboodschappen  '])
            ->assertCreated()
            ->assertJsonPath('list.name', 'Weekboodschappen')
            ->assertJsonPath('list.items', [])
            ->assertJsonPath('list.total_cents', 0)
            ->json('list.id');

        $this->patchJson("/lists/{$id}", ['name' => 'Zaterdag'])
            ->assertOk()
            ->assertJsonPath('list.name', 'Zaterdag');

        $this->postJson("/lists/{$id}/items", $this->product())->assertCreated();

        $this->getJson('/lists')
            ->assertOk()
            ->assertJsonCount(1, 'lists')
            ->assertJsonPath('lists.0.name', 'Zaterdag')
            ->assertJsonPath('lists.0.item_count', 1)
            ->assertJsonPath('lists.0.total_cents', 799);

        $this->deleteJson("/lists/{$id}")->assertNoContent();

        $this->assertDatabaseCount('shopping_lists', 0);
        $this->assertDatabaseCount('shopping_list_items', 0);
        $this->getJson("/lists/{$id}")->assertNotFound();
    }

    public function test_list_name_is_validated(): void
    {
        $this->postJson('/lists', ['name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'Geef de lijst een naam.']);

        $list = ShoppingList::create(['name' => 'A']);
        $this->patchJson("/lists/{$list->id}", ['name' => str_repeat('x', 101)])->assertUnprocessable();
    }

    public function test_adding_an_item_and_incrementing_an_existing_one(): void
    {
        $list = ShoppingList::create(['name' => 'Test']);

        $this->postJson("/lists/{$list->id}/items", $this->product())
            ->assertCreated()
            ->assertJsonPath('list.items.0.picnic_product_id', 's1016222')
            ->assertJsonPath('list.items.0.quantity', 1)
            ->assertJsonPath('list.items.0.price_cents', 799)
            ->assertJsonPath('list.items.0.image_url', 'https://storefront-prod.nl.picnicinternational.com/static/images/'.self::IMAGE_ID.'/medium.png')
            ->assertJsonPath('list.items.0.image_src', route('picnic.image', self::IMAGE_ID));

        // Same product again: quantity goes up, price snapshot is kept.
        $this->postJson("/lists/{$list->id}/items", $this->product(['price_cents' => 899, 'quantity' => 2]))
            ->assertOk()
            ->assertJsonCount(1, 'list.items')
            ->assertJsonPath('list.items.0.quantity', 3)
            ->assertJsonPath('list.items.0.price_cents', 799)
            ->assertJsonPath('list.total_cents', 3 * 799);

        $this->assertDatabaseCount('shopping_list_items', 1);
    }

    public function test_increment_is_capped_at_the_maximum(): void
    {
        $list = ShoppingList::create(['name' => 'Test']);
        $this->postJson("/lists/{$list->id}/items", $this->product(['quantity' => 998]))->assertCreated();
        $this->postJson("/lists/{$list->id}/items", $this->product(['quantity' => 5]))
            ->assertOk()
            ->assertJsonPath('list.items.0.quantity', 999);
    }

    public function test_item_input_is_validated(): void
    {
        $list = ShoppingList::create(['name' => 'Test']);

        $this->postJson("/lists/{$list->id}/items", $this->product([
            'picnic_product_id' => '../etc',
            'price_cents' => -1,
            'image_id' => 'https://evil.example/x.png',
            'quantity' => 0,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['picnic_product_id', 'price_cents', 'image_id', 'quantity']);

        $this->postJson("/lists/{$list->id}/items", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['picnic_product_id', 'name', 'price_cents']);

        $this->postJson('/lists/999/items', $this->product())->assertNotFound();
    }

    public function test_update_quantity_remove_item_and_totals(): void
    {
        $list = ShoppingList::create(['name' => 'Test']);
        $this->postJson("/lists/{$list->id}/items", $this->product())->assertCreated();
        $this->postJson("/lists/{$list->id}/items", $this->product([
            'picnic_product_id' => 's1140995',
            'name' => 'Picnic Caffè Luca classic',
            'price_cents' => 565,
            'image_id' => null,
        ]))->assertCreated();

        $coffee = $list->items()->where('picnic_product_id', 's1016222')->firstOrFail();
        $luca = $list->items()->where('picnic_product_id', 's1140995')->firstOrFail();

        $this->patchJson("/lists/{$list->id}/items/{$coffee->id}", ['quantity' => 4])
            ->assertOk()
            ->assertJsonPath('list.items.0.quantity', 4)
            ->assertJsonPath('list.items.0.line_total_cents', 4 * 799)
            ->assertJsonPath('list.items.1.line_total_cents', 565)
            ->assertJsonPath('list.items.1.image_src', null)
            ->assertJsonPath('list.item_count', 5)
            ->assertJsonPath('list.total_cents', 4 * 799 + 565);

        $this->patchJson("/lists/{$list->id}/items/{$coffee->id}", ['quantity' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity' => 'Het aantal moet tussen 1 en 999 liggen.']);

        $this->deleteJson("/lists/{$list->id}/items/{$luca->id}")
            ->assertOk()
            ->assertJsonCount(1, 'list.items')
            ->assertJsonPath('list.total_cents', 4 * 799);

        $this->assertModelMissing($luca);
    }

    public function test_items_are_scoped_to_their_list(): void
    {
        $a = ShoppingList::create(['name' => 'A']);
        $b = ShoppingList::create(['name' => 'B']);
        $item = $a->items()->create([
            'picnic_product_id' => 's1', 'name' => 'X', 'price_cents' => 100, 'quantity' => 1,
        ]);

        $this->patchJson("/lists/{$b->id}/items/{$item->id}", ['quantity' => 2])->assertNotFound();
        $this->deleteJson("/lists/{$b->id}/items/{$item->id}")->assertNotFound();

        $this->assertSame(1, ShoppingListItem::find($item->id)->quantity);
    }
}
