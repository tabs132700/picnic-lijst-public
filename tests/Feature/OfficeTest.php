<?php

namespace Tests\Feature;

use App\Models\Favorite;
use App\Models\ShoppingList;
use App\Models\Wish;
use App\Services\Access;
use App\Services\Picnic\Allergens;
use App\Services\Picnic\PicnicClient;
use App\Services\Picnic\PicnicProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/** Standard order, budget, names, requests, prices of favourites, allergens and barcodes. */
class OfficeTest extends TestCase
{
    use RefreshDatabase;

    private const MILK = ['id' => 's100', 'name' => 'Halfvolle melk', 'price_cents' => 149, 'unit_quantity' => '1 liter', 'image_id' => 'abc123'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function signInAs(string $role): void
    {
        $access = app(Access::class);
        $access->setPin(Access::ADMIN, '111111');
        $access->setPin(Access::WORKER, '222222');
        $this->withCookie(Access::COOKIE, $access->proof($role))->withCredentials();
    }

    /** The real client, except for what a test replaces. */
    private function picnic(callable $expect): void
    {
        $mock = Mockery::mock(PicnicClient::class, [config('picnic'), app('cache.store'), app('encrypter')])->makePartial();
        $expect($mock);
        $this->app->instance(PicnicClient::class, $mock);
    }

    public function test_one_list_at_a_time_is_the_standard_order(): void
    {
        [$a, $b] = [ShoppingList::create(['name' => 'A']), ShoppingList::create(['name' => 'B'])];

        $this->putJson("/lists/{$a->id}/standard", ['on' => true])->assertOk()->assertJsonPath('list.is_standard', true);
        $this->putJson("/lists/{$b->id}/standard", ['on' => true])->assertOk();
        $this->assertSame([$b->id], ShoppingList::where('is_standard', true)->pluck('id')->all());

        $this->postJson("/lists/{$b->id}/copy")->assertJsonPath('list.is_standard', false);
        $this->putJson("/lists/{$b->id}/standard", ['on' => false])->assertJsonPath('list.is_standard', false);
    }

    public function test_the_budget_comes_with_the_lists(): void
    {
        $this->getJson('/lists')->assertJsonPath('budget_cents', null);
        $this->putJson('/budget', ['budget_cents' => 7550])->assertOk();
        $this->getJson('/lists')->assertJsonPath('budget_cents', 7550);
        $this->putJson('/budget', ['budget_cents' => -1])->assertUnprocessable();
        $this->putJson('/budget', ['budget_cents' => 0])->assertJsonPath('budget_cents', null);
    }

    public function test_a_product_remembers_everyone_who_added_it(): void
    {
        $list = ShoppingList::create(['name' => 'Week']);
        $add = fn (?string $name) => $this->postJson("/lists/{$list->id}/items", [
            'picnic_product_id' => 's100', 'name' => 'Melk', 'price_cents' => 149, 'added_by' => $name,
        ]);

        $add('Sam')->assertJsonPath('list.items.0.added_by', 'Sam');
        $add('Noor')->assertJsonPath('list.items.0.added_by', 'Sam, Noor');
        $add('Sam')->assertJsonPath('list.items.0.added_by', 'Sam, Noor');
        $add(null)->assertJsonPath('list.items.0.added_by', 'Sam, Noor')->assertJsonPath('list.items.0.quantity', 4);
        $add('Sam, Noor')->assertUnprocessable();
    }

    public function test_an_approved_request_goes_on_the_list_once(): void
    {
        $this->signInAs(Access::ADMIN);
        $list = ShoppingList::create(['name' => 'Week']);
        $this->postJson('/wishes', ['body' => 'Halfvolle melk', 'quantity' => 2, 'requested_by' => 'Sam', 'product' => self::MILK])
            ->assertOk()->assertJsonPath('wishes.0.status', 'open');
        $id = Wish::value('id');

        $this->patchJson("/wishes/{$id}", ['status' => 'approved'])->assertUnprocessable();
        $this->patchJson("/wishes/{$id}", ['status' => 'approved', 'list_id' => 999])->assertUnprocessable();
        $this->patchJson("/wishes/{$id}", ['status' => 'approved', 'list_id' => $list->id])->assertJsonPath('wishes.0.status', 'approved');
        $this->patchJson("/wishes/{$id}", ['status' => 'approved', 'list_id' => $list->id])->assertOk();

        $item = $list->items()->sole();
        $this->assertSame([2, 'Sam', 'abc123'], [$item->quantity, $item->added_by, $item->imageId()]);
    }

    public function test_a_request_in_words_needs_no_list_and_old_answers_disappear(): void
    {
        $this->postJson('/wishes', ['body' => ''])->assertUnprocessable();
        $this->postJson('/wishes', ['body' => 'Koffie'])->assertOk();
        $this->patchJson('/wishes/'.Wish::value('id'), ['status' => 'declined'])->assertJsonPath('wishes.0.status', 'declined');

        $this->travel(8)->days();
        $this->getJson('/wishes')->assertJsonCount(0, 'wishes');
    }

    public function test_a_worker_can_ask_but_not_decide(): void
    {
        $this->signInAs(Access::WORKER);
        $list = ShoppingList::create(['name' => 'Week']);
        $this->postJson('/wishes', ['body' => 'Koffie'])->assertOk();

        $this->patchJson('/wishes/'.Wish::value('id'), ['status' => 'approved'])->assertForbidden();
        $this->putJson("/lists/{$list->id}/standard", ['on' => true])->assertForbidden();
        $this->putJson('/budget', ['budget_cents' => 100])->assertForbidden();
        $this->get('/')->assertOk()->assertDontSee('id="budget-form"', false)->assertDontSee('id="standard-list"', false);
    }

    public function test_price_of_a_favourite_comes_from_the_search_and_else_from_the_product(): void
    {
        Favorite::create(['picnic_product_id' => 's100', 'name' => 'Halfvolle melk', 'price_cents' => 149]);
        $this->picnic(function ($mock) {
            $mock->shouldReceive('search')->andReturn(
                [new PicnicProduct('s100', 'Halfvolle melk', 129, promotion: 'nu €1.29', originalPriceCents: 149)],
                [new PicnicProduct('s999', 'Andere melk', 99)],
            );
            $mock->shouldReceive('product')->once()->andReturn(new PicnicProduct('s100', 'Halfvolle melk', 155));
        });

        $this->getJson('/favorites/s100/price')->assertJsonPath('product.price_cents', 129)->assertJsonPath('product.promotion', 'nu €1.29');
        $this->getJson('/favorites/s100/price')->assertJsonPath('product.price_cents', 155);
        $this->getJson('/favorites/s1/price')->assertNotFound();
    }

    public function test_allergens_are_yes_maybe_no_or_unknown(): void
    {
        $bread = Allergens::from([
            'contains' => ['Mais', 'Gluten', 'Soja'],
            'may_contain' => ['Ei', 'Melk', 'Noten'],
            'ingredients' => 'VolkorenTARWEmeel, water, natuurazijn, boekweitgrutten, melkzuur, erwteneiwit. Kan sporen van PINDA bevatten.',
        ]);
        $this->assertSame(
            ['gluten' => 'yes', 'melk' => 'maybe', 'ei' => 'maybe', 'noten' => 'maybe', 'pinda' => 'maybe', 'soja' => 'yes', 'vis' => 'no', 'varken' => 'no'],
            array_intersect_key($bread, array_flip(['gluten', 'melk', 'ei', 'noten', 'pinda', 'soja', 'vis', 'varken'])),
        );

        $tomato = Allergens::from(['contains' => [], 'may_contain' => [], 'ingredients' => null]);
        $this->assertSame(['unknown'], array_values(array_unique($tomato)));
        $this->assertSame(['unknown'], array_values(array_unique(Allergens::from(null))));

        $milk = Allergens::from(['contains' => ['Melk'], 'may_contain' => [], 'ingredients' => null]);
        $this->assertSame(['yes', 'no', 'unknown'], [$milk['melk'], $milk['noten'], $milk['varken']]);
    }

    public function test_words_that_only_look_like_an_allergen_do_not_count(): void
    {
        $level = fn (string $key, string $text) => Allergens::from(['contains' => [], 'may_contain' => [], 'ingredients' => $text])[$key];

        foreach ([['melk', 'kokosmelk, cacaoboter, boterhamkruiden, pindakaas'], ['ei', 'eikenhout, weinig, prei'], ['noten', 'kokosnoten, nootmuskaat'],
            ['varken', 'hamburgerkruiden, champignons'], ['vis', 'visie, viscose'], ['gluten', 'glutenvrij zetmeel']] as [$key, $text]) {
            $this->assertSame('no', $level($key, $text), "{$key}: {$text}");
        }
        foreach ([['melk', 'weipoeder'], ['melk', 'roomboter'], ['ei', 'vrije-uitloop-ei'], ['ei', 'EIGEEL'], ['noten', 'HAZELNOTEN'], ['vis', 'koolvis'],
            ['varken', '80% varkensvlees'], ['varken', 'achterham'], ['schaaldieren', 'garnalen']] as [$key, $text]) {
            $this->assertSame('yes', $level($key, $text), "{$key}: {$text}");
        }
        $this->assertSame('maybe', $level('varken', 'suiker, gelatine'));
        $this->assertSame('no', $level('varken', 'suiker, rundergelatine'));
    }

    public function test_a_barcode_is_looked_up_without_a_session_or_following_the_link(): void
    {
        Http::fake([
            '*/qr/gtin/8710398527325' => Http::response('', 302, ['Location' => 'https://picnic.app/link/store/storefront/product-detail;id=s100']),
            '*/qr/gtin/*' => Http::response('', 302, ['Location' => 'https://picnic.app/link/store/storefront']),
        ]);
        $this->picnic(fn ($mock) => $mock->shouldReceive('product')->with('s100')->once()->andReturn(new PicnicProduct('s100', 'Chips', 199, imageId: 'abc')));

        $this->getJson('/picnic/barcode/8710398527325')->assertOk()
            ->assertJsonPath('product.name', 'Chips')->assertJsonPath('product.image_src', route('picnic.image', 'abc'));
        $this->getJson('/picnic/barcode/4006381333931')->assertNotFound()->assertJsonPath('message', 'Picnic kent deze barcode niet. Zoek het product op naam.');
        $this->getJson('/picnic/barcode/123')->assertNotFound();

        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request->hasHeader(PicnicClient::AUTH_HEADER));
    }
}
