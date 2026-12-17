<?php

namespace Tests\Unit;

use App\Services\Picnic\PicnicProduct;
use App\Services\Picnic\PicnicResponseParser;
use PHPUnit\Framework\TestCase;

class PicnicResponseParserTest extends TestCase
{
    private PicnicResponseParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = new PicnicResponseParser(fn (string $id) => "https://img.test/{$id}/tile-medium.webp");
    }

    private function fixture(string $name): mixed
    {
        return json_decode(file_get_contents(__DIR__."/../Fixtures/{$name}"), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_it_parses_the_old_style_search_response(): void
    {
        $products = $this->parser->parseSearch($this->fixture('search_old_style.json'));

        $this->assertSame(['10511523', '10209872', '10100001'], array_map(fn (PicnicProduct $p) => $p->id, $products));

        [$first, $second, $third] = $products;
        $this->assertSame('Douwe Egberts aroma rood filterkoffie', $first->name);
        $this->assertSame(999, $first->priceCents);
        $this->assertSame('500 gram', $first->unitQuantity);
        $this->assertSame('aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44', $first->imageId);
        $this->assertSame('https://img.test/aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44/tile-medium.webp', $first->imageUrl);

        // Float prices are normalised to integer cents.
        $this->assertSame(449, $second->priceCents);

        // Products without an image still parse.
        $this->assertNull($third->imageId);
        $this->assertNull($third->imageUrl);
    }

    public function test_it_parses_the_page_style_search_response(): void
    {
        $products = $this->parser->parseSearch($this->fixture('search_page_style.json'));

        // Category/header/image-config nodes are ignored, duplicates removed and
        // tiles without a display_price skipped.
        $this->assertSame(['s1016222', 's1140995'], array_map(fn (PicnicProduct $p) => $p->id, $products));

        $this->assertSame('Picnic aromatico filterkoffie', $products[0]->name);
        $this->assertSame(799, $products[0]->priceCents);
        $this->assertSame('500 gram', $products[0]->unitQuantity);

        // Picnic colour codes are stripped from names.
        $this->assertSame('Picnic Caffè Luca classic', $products[1]->name);
        $this->assertSame(565, $products[1]->priceCents);
    }

    public function test_it_reads_deals_from_the_tile_around_a_product(): void
    {
        $tile = fn (string $id, int $price, array $deal) => [
            'analytics' => ['contexts' => [['data' => $deal]]],
            'content' => ['sellingUnit' => ['id' => $id, 'name' => "Product {$id}", 'display_price' => $price] + ($id === 's1' ? ['max_count' => 50] : [])],
        ];

        $products = $this->parser->parseSearch(['children' => [
            $tile('s1', 501, ['promotion_label' => '25% korting', 'strikethrough_price' => 669, 'show_strikethrough_price' => true]),
            $tile('s2', 489, ['promotion_label' => '3 voor €9.95', 'strikethrough_price' => 499, 'show_strikethrough_price' => false]),
            $tile('s3', 100, ['template_id' => 'x']),
            $tile('s4', 809, ['promotion_label' => 'Family', 'strikethrough_price' => 899, 'show_strikethrough_price' => true]),
        ]]);

        $this->assertSame(['25% korting', 669], [$products[0]->promotion, $products[0]->originalPriceCents]);
        $this->assertSame(['3 voor €9.95', null], [$products[1]->promotion, $products[1]->originalPriceCents]);
        $this->assertNull($products[2]->promotion);
        $this->assertSame([50, null], [$products[0]->maxCount, $products[1]->maxCount]);
        $this->assertSame(['Family: € 8,09', 899, null], [$products[3]->promotion, $products[3]->priceCents, $products[3]->originalPriceCents]);
    }

    public function test_it_limits_results(): void
    {
        $items = [];
        for ($i = 1; $i <= 50; $i++) {
            $items[] = ['wrapper' => ['id' => "s{$i}", 'name' => "Product {$i}", 'display_price' => $i * 10]];
        }

        $products = $this->parser->parseSearch(['body' => ['children' => $items]], 30);

        $this->assertCount(30, $products);
        $this->assertSame('s30', $products[29]->id);
    }

    public function test_it_survives_unexpected_shapes(): void
    {
        $this->assertSame([], $this->parser->parseSearch(null));
        $this->assertSame([], $this->parser->parseSearch('nope'));
        $this->assertSame([], $this->parser->parseSearch(['error' => ['code' => 'X']]));
        $this->assertSame([], $this->parser->parseSearch([
            ['id' => ['nested'], 'name' => 'Bad id', 'display_price' => 100],
            ['id' => 'x1', 'name' => 'Bool price', 'display_price' => true],
            ['id' => 'x2', 'name' => 'String price', 'display_price' => '1,99'],
            ['id' => 'x3', 'name' => '   ', 'display_price' => 100],
            ['id' => 'x4', 'name' => 'Bad image', 'display_price' => -5],
        ]));
    }

    public function test_it_parses_a_product_details_page(): void
    {
        $product = $this->parser->parseProduct($this->fixture('product_details_page.json'), 's1016222');

        $this->assertNotNull($product);
        $this->assertSame('s1016222', $product->id);
        $this->assertSame('Aromatico filterkoffie', $product->name);
        $this->assertSame(799, $product->priceCents);
        $this->assertSame('500 gram', $product->unitQuantity);
        $this->assertSame('ff66aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44ee55ff66aa11bb22cc33', $product->imageId);
    }

    public function test_it_parses_an_old_style_article(): void
    {
        $product = $this->parser->parseProduct(
            ['id' => '10511523', 'name' => 'Koffie', 'price' => 999, 'unit_quantity' => '500 gram'],
            '10511523',
        );

        $this->assertSame(999, $product?->priceCents);
        $this->assertNull($this->parser->parseProduct(['body' => []], 'x'));
    }
}
