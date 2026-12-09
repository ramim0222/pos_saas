<?php

/*
 * Phase 10: big catalogues. The till keeps its products on the device and
 * downloads only what changed; the inventory page and its dialogs page and
 * search in the database instead of loading every product.
 */

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Services\ShiftService;
use App\Services\StockService;
use App\Support\CurrentStore;
use App\Support\TillCatalog;
use Illuminate\Support\Carbon;

function catalogueStore(string $tag): object
{
    $store = Store::factory()->create(['name' => "{$tag} Store"]);

    return CurrentStore::run($store, function () use ($store, $tag) {
        $owner = User::factory()->create(['role' => 'owner']);
        $main = Branch::create(['name' => "{$tag} Main", 'is_active' => true]);
        $second = Branch::create(['name' => "{$tag} Second", 'is_active' => true]);
        $owner->branches()->attach([$main->id, $second->id]);

        $make = fn (string $name, array $extra = []) => Product::create($extra + [
            'name' => "{$tag} {$name}", 'sku' => "{$tag}-{$name}", 'unit_type' => 'pcs', 'tax_class' => 'standard',
            'status' => 'active', 'price' => 100, 'reorder_point' => 5,
        ]);
        $rice = $make('Rice', ['barcode' => "{$tag}111"]);
        $soap = $make('Soap');
        $tea = $make('Tea');
        StockService::receive($rice->id, null, $main->id, 50, 60, 'purchase_receipt');
        StockService::receive($soap->id, null, $main->id, 3, 30, 'purchase_receipt');
        StockService::receive($rice->id, null, $second->id, 7, 60, 'purchase_receipt');

        $shift = ShiftService::open($owner, $main->id, 0);

        return (object) compact('store', 'owner', 'main', 'second', 'rice', 'soap', 'tea', 'shift');
    });
}

test('the till downloads its catalogue once, then only what changed', function () {
    Carbon::setTestNow('2026-12-10 10:00:00');
    $a = catalogueStore('Alpha');
    catalogueStore('Beta');
    $this->actingAs($a->owner);
    Carbon::setTestNow('2026-12-10 10:02:00');

    $full = $this->getJson(route('admin.pos.catalog'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
    expect($full['full'])->toBeTrue()
        ->and(array_column($full['products'], 'name'))->toBe(['Alpha Rice', 'Alpha Soap', 'Alpha Tea'])
        ->and($full['products'][0]['stock'])->toBe(50)
        ->and($full['products'][0]['barcode'])->toBe('Alpha111');

    // Nothing changed: nothing to send.
    Carbon::setTestNow('2026-12-10 10:05:00');
    $quiet = $this->getJson(route('admin.pos.catalog', ['since' => $full['cursor'], 'branch' => $a->main->id]))->json();
    expect($quiet['full'])->toBeFalse()->and($quiet['products'])->toBe([])->and($quiet['removed'])->toBe([]);

    // Stock moves at this branch, a variant is added, another product is switched off.
    Carbon::setTestNow('2026-12-10 10:10:00');
    $since = $quiet['cursor'];
    StockService::change($a->rice->id, null, $a->main->id, -2, 'adjustment');
    ProductVariant::create(['product_id' => $a->tea->id, 'name' => 'Green', 'sku' => 'TEA-G', 'price' => 120]);
    $a->soap->update(['status' => 'inactive']);

    $delta = $this->getJson(route('admin.pos.catalog', ['since' => $since, 'branch' => $a->main->id]))->json();
    expect($delta['full'])->toBeFalse()
        ->and(array_column($delta['products'], 'name'))->toBe(['Alpha Rice', 'Alpha Tea'])
        ->and($delta['products'][0]['stock'])->toBe(48)
        ->and($delta['products'][1]['variants'][0]['sku'])->toBe('TEA-G')
        ->and($delta['removed'])->toBe([$a->soap->id]);

    // Stock moving at another branch isn't this till's business.
    Carbon::setTestNow('2026-12-10 10:15:00');
    $since = $this->getJson(route('admin.pos.catalog', ['since' => $delta['cursor'], 'branch' => $a->main->id]))->json('cursor');
    Carbon::setTestNow('2026-12-10 10:16:00');
    StockService::change($a->rice->id, null, $a->second->id, -1, 'adjustment');
    expect($this->getJson(route('admin.pos.catalog', ['since' => $since, 'branch' => $a->main->id]))->json('products'))->toBe([]);

    // A deleted product, and a new image on another, both reach the till.
    Carbon::setTestNow('2026-12-10 10:20:00');
    $a->tea->delete();
    ProductImage::create(['product_id' => $a->rice->id, 'path' => 'products/rice.jpg', 'sort_order' => 0]);
    $delta = $this->getJson(route('admin.pos.catalog', ['since' => $since, 'branch' => $a->main->id]))->json();
    expect(array_column($delta['products'], 'id'))->toBe([$a->rice->id])
        ->and($delta['products'][0]['image'])->toEndWith('products/rice.jpg')
        ->and($delta['removed'])->toBe([$a->tea->id]);

    // An old copy, or one for another branch, is replaced whole.
    expect($this->getJson(route('admin.pos.catalog', ['since' => now()->subDays(2)->toIso8601String(), 'branch' => $a->main->id]))->json('full'))->toBeTrue()
        ->and($this->getJson(route('admin.pos.catalog', ['since' => $since, 'branch' => $a->second->id]))->json('full'))->toBeTrue()
        ->and($this->getJson(route('admin.pos.catalog', ['since' => 'not a date', 'branch' => $a->main->id]))->json('full'))->toBeTrue();

    Carbon::setTestNow();
});

test('the cursor overlaps so a change saved during the download is not missed', function () {
    Carbon::setTestNow('2026-12-10 09:00:00');
    $a = catalogueStore('Alpha');
    $this->actingAs($a->owner);
    Carbon::setTestNow('2026-12-10 10:00:00');

    $cursor = $this->getJson(route('admin.pos.catalog'))->json('cursor');
    expect(Carbon::parse($cursor)->equalTo(now()->subSeconds(TillCatalog::OVERLAP_SECONDS)))->toBeTrue();

    // Saved in the same second the download started.
    $a->soap->update(['price' => 55]);
    $delta = $this->getJson(route('admin.pos.catalog', ['since' => $cursor, 'branch' => $a->main->id]))->json();
    expect(array_column($delta['products'], 'price'))->toEqual([55]);

    Carbon::setTestNow();
});

test('editing a product on the products page marks it changed for tills', function () {
    $a = catalogueStore('Alpha');
    $this->actingAs($a->owner);
    $variant = ProductVariant::create(['product_id' => $a->tea->id, 'name' => 'Green', 'sku' => 'TEA-G', 'price' => 120]);

    $this->travel(5)->minutes();
    $before = $a->tea->fresh()->updated_at;
    $this->travel(5)->minutes();
    $variant->delete();

    expect($a->tea->fresh()->updated_at->gt($before))->toBeTrue();
});

test('the till needs an open shift for its catalogue', function () {
    $a = catalogueStore('Alpha');
    $this->actingAs($a->owner);
    ShiftService::close($a->shift, 0, null, $a->owner);

    $this->getJson(route('admin.pos.catalog'))->assertStatus(409);
});

test('the inventory page pages, searches and filters in the database', function () {
    $a = catalogueStore('Alpha');
    catalogueStore('Beta');
    $this->actingAs($a->owner);

    $this->get(route('admin.inventory.index'))->assertInertia(fn ($page) => $page
        ->missing('products')
        ->missing('stockLevels')
        ->has('rows', 3)
        ->where('pagination.total', 3)
        ->where('rows.0.name', 'Alpha Rice')
        ->where('rows.0.stock', 57)
        ->where('rows.1.status', 'low')
        ->where('rows.2.status', 'out')
        // 57 rice at 60, 3 soap at 30.
        ->where('summary.total_stock_value', 3510)
        ->where('summary.total_skus', 3)
        ->where('summary.low_stock', 1)
        ->where('summary.out_of_stock', 1));

    $this->get(route('admin.inventory.index', ['branch' => $a->second->id]))->assertInertia(fn ($page) => $page
        ->where('rows.0.stock', 7)
        ->where('summary.total_stock_value', 420)
        ->where('summary.out_of_stock', 2));

    $this->get(route('admin.inventory.index', ['search' => 'soap']))->assertInertia(fn ($page) => $page
        ->has('rows', 1)->where('rows.0.name', 'Alpha Soap')->where('filters.search', 'soap'));
    $this->get(route('admin.inventory.index', ['status' => 'out']))->assertInertia(fn ($page) => $page
        ->has('rows', 1)->where('rows.0.name', 'Alpha Tea')
        // The cards describe the whole branch, not the filtered page.
        ->where('summary.total_skus', 3));
});

test('stock is valued at the variant cost when it has one, and uncosted stock is counted apart', function () {
    $a = catalogueStore('Alpha');
    $this->actingAs($a->owner);

    CurrentStore::run($a->store, function () use ($a) {
        $variant = ProductVariant::create(['product_id' => $a->tea->id, 'name' => 'Green', 'sku' => 'TEA-G', 'price' => 120, 'cost_price' => 10]);
        StockService::receive($a->tea->id, $variant->id, $a->main->id, 4, 10, 'purchase_receipt');
        $free = Product::create(['name' => 'Alpha Free', 'sku' => 'FREE', 'unit_type' => 'pcs', 'tax_class' => 'standard', 'status' => 'active', 'price' => 5, 'reorder_point' => 0]);
        StockService::change($free->id, null, $a->main->id, 9, 'adjustment');
    });

    $this->get(route('admin.inventory.index', ['branch' => $a->main->id]))->assertInertia(fn ($page) => $page
        // 50×60 + 3×30 + 4×10, and the free product adds nothing.
        ->where('summary.total_stock_value', 3130)
        ->where('summary.uncosted_items', 1));
});

test('the inventory dialogs find products on the server, with stock only at branches the user may see', function () {
    $a = catalogueStore('Alpha');
    $b = catalogueStore('Beta');

    $this->actingAs($a->owner);
    $found = $this->getJson(route('admin.inventory.products', ['search' => 'Alpha111']))->assertOk()->json();
    expect(array_column($found, 'name'))->toBe(['Alpha Rice'])
        ->and(collect($found[0]['stock'])->sum('quantity'))->toBe(57);

    expect(array_column($this->getJson(route('admin.inventory.products', ['ids' => [$a->soap->id, $b->rice->id]]))->json(), 'name'))->toBe(['Alpha Soap'])
        ->and($this->getJson(route('admin.inventory.products', ['search' => 'Beta']))->json())->toBe([])
        ->and($this->getJson(route('admin.inventory.products', ['limit' => 2]))->json())->toHaveCount(2);

    // A manager at the second branch sees only that branch's stock.
    $manager = CurrentStore::run($a->store, function () use ($a) {
        $m = User::factory()->role('manager')->create();
        $m->branches()->attach($a->second->id);

        return $m;
    });
    $this->actingAs($manager);
    $rice = $this->getJson(route('admin.inventory.products', ['search' => 'Rice']))->json('0.stock');
    expect($rice)->toBe([['variant_id' => null, 'branch_id' => $a->second->id, 'quantity' => 7]]);
});
