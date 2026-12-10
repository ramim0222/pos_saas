<?php

/*
 * Phase 2: stock foundation. StockService is the only stock writer, and for
 * every product the sum of its movements equals its stock level.
 */

use App\Models\Branch;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockCount;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\TransferRequest;
use App\Models\Unit;
use App\Models\User;
use App\Services\StockService;
use App\Support\StockAudit;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/** A signed-in store owner with two branches and a product without variants. */
function stockStore(): object
{
    $owner = User::factory()->create(['role' => 'owner']);
    test()->actingAs($owner);

    $main = Branch::create(['name' => 'Main', 'is_active' => true]);
    $second = Branch::create(['name' => 'Second', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Rice 5kg', 'sku' => 'RICE-5', 'unit_type' => 'pcs', 'tax_class' => 'standard',
        'status' => 'active', 'price' => 650, 'reorder_point' => 2,
    ]);

    return (object) compact('owner', 'main', 'second', 'product');
}

function level(int $productId, int $branchId, ?int $variantId = null): int
{
    return (int) StockLevel::where('product_id', $productId)->where('branch_id', $branchId)
        ->where('variant_key', $variantId ?? 0)->value('quantity');
}

/* ---------- StockService ---------- */

test('every change writes a movement, so movements always add up to the level', function () {
    $s = stockStore();

    StockService::change($s->product->id, null, $s->main->id, 20, 'opening_stock');
    StockService::change($s->product->id, null, $s->main->id, -3, 'sale');
    StockService::transfer($s->product->id, null, $s->main->id, $s->second->id, 5);
    StockService::receive($s->product->id, null, $s->second->id, 10, 500, 'purchase_receipt');

    expect(level($s->product->id, $s->main->id))->toBe(12);
    expect(level($s->product->id, $s->second->id))->toBe(15);
    expect(StockMovement::count())->toBe(5);
    expect(StockAudit::mismatches())->toBeEmpty();
});

test('stock audit spots a level changed without a movement', function () {
    $s = stockStore();
    StockService::change($s->product->id, null, $s->main->id, 10, 'opening_stock');

    StockLevel::where('product_id', $s->product->id)->update(['quantity' => 7]);

    expect(StockAudit::mismatches())->toHaveCount(1);
    $this->artisan('stock:check')->assertFailed();
});

test('stock can never go below zero', function () {
    $s = stockStore();
    StockService::change($s->product->id, null, $s->main->id, 2, 'opening_stock');

    expect(fn () => StockService::change($s->product->id, null, $s->main->id, -3, 'adjustment'))
        ->toThrow(ValidationException::class);
    expect(level($s->product->id, $s->main->id))->toBe(2);
});

test('a short transfer moves nothing instead of part of it (B21)', function () {
    $s = stockStore();
    StockService::change($s->product->id, null, $s->main->id, 4, 'opening_stock');

    expect(fn () => StockService::transfer($s->product->id, null, $s->main->id, $s->second->id, 5))
        ->toThrow(ValidationException::class);

    expect(level($s->product->id, $s->main->id))->toBe(4);
    expect(level($s->product->id, $s->second->id))->toBe(0);
    expect(StockMovement::whereIn('type', ['transfer_in', 'transfer_out'])->count())->toBe(0);
});

test('a product without variants can have only one stock row per branch (B23)', function () {
    $s = stockStore();
    StockService::change($s->product->id, null, $s->main->id, 1, 'opening_stock');

    expect(fn () => StockLevel::create(['product_id' => $s->product->id, 'variant_id' => null, 'branch_id' => $s->main->id, 'quantity' => 5]))
        ->toThrow(QueryException::class);
});

test('a product with variants needs a variant that belongs to it (B36)', function () {
    $s = stockStore();
    $shirt = Product::create([
        'name' => 'T-shirt', 'sku' => 'TS', 'unit_type' => 'pcs', 'tax_class' => 'standard', 'status' => 'active', 'price' => 500, 'reorder_point' => 1,
    ]);
    $small = ProductVariant::create(['product_id' => $shirt->id, 'name' => 'S', 'sku' => 'TS-S', 'price' => 500]);
    $otherVariant = ProductVariant::create(['product_id' => $s->product->id, 'name' => '10kg', 'sku' => 'RICE-10', 'price' => 1200]);

    expect(fn () => StockService::requireMatchingVariant($shirt->id, null, 'variant_id'))->toThrow(ValidationException::class);
    expect(fn () => StockService::requireMatchingVariant($shirt->id, $otherVariant->id, 'variant_id'))->toThrow(ValidationException::class);
    StockService::requireMatchingVariant($shirt->id, $small->id, 'variant_id');

    $this->post(route('admin.inventory.adjust'), [
        'product_id' => $shirt->id, 'branch_id' => $s->main->id, 'type' => 'add', 'quantity' => 3, 'reason' => 'correction',
    ])->assertSessionHasErrors('variant_id');
    expect(StockMovement::count())->toBe(0);
});

test('receiving updates the weighted average cost', function () {
    $s = stockStore();

    StockService::receive($s->product->id, null, $s->main->id, 10, 500, 'purchase_receipt');
    expect((float) $s->product->fresh()->cost_price)->toBe(500.0);

    StockService::receive($s->product->id, null, $s->second->id, 30, 600, 'purchase_receipt');
    // (10 × 500 + 30 × 600) / 40
    expect((float) $s->product->fresh()->cost_price)->toBe(575.0);
    expect((float) StockMovement::latest('id')->first()->unit_cost)->toBe(600.0);
});

test('batches are used soonest-expiry first and travel with transfers', function () {
    $s = stockStore();
    StockService::receive($s->product->id, null, $s->main->id, 5, 500, 'purchase_receipt', [], ['batch_number' => 'LATE', 'expiry_date' => now()->addMonths(6)->toDateString()]);
    StockService::receive($s->product->id, null, $s->main->id, 5, 500, 'purchase_receipt', [], ['batch_number' => 'SOON', 'expiry_date' => now()->addMonth()->toDateString()]);

    StockService::change($s->product->id, null, $s->main->id, -3, 'sale');
    expect(ProductBatch::where('batch_number', 'SOON')->where('branch_id', $s->main->id)->value('quantity'))->toBe(2);
    expect(ProductBatch::where('batch_number', 'LATE')->where('branch_id', $s->main->id)->value('quantity'))->toBe(5);

    StockService::transfer($s->product->id, null, $s->main->id, $s->second->id, 4);
    expect(ProductBatch::where('branch_id', $s->second->id)->pluck('quantity', 'batch_number')->all())
        ->toEqual(['SOON' => 2, 'LATE' => 2]);
    expect((int) ProductBatch::where('branch_id', $s->main->id)->sum('quantity'))->toBe(level($s->product->id, $s->main->id));
});

/* ---------- Screens that change stock ---------- */

test('adjusting below zero is refused', function () {
    $s = stockStore();
    StockService::change($s->product->id, null, $s->main->id, 2, 'opening_stock');

    $this->post(route('admin.inventory.adjust'), [
        'product_id' => $s->product->id, 'branch_id' => $s->main->id, 'type' => 'remove', 'quantity' => 5, 'reason' => 'damage',
    ])->assertSessionHasErrors('quantity');

    expect(level($s->product->id, $s->main->id))->toBe(2);
});

test('a multi-line transfer moves every line or none', function () {
    $s = stockStore();
    $oil = Product::create(['name' => 'Oil', 'sku' => 'OIL', 'unit_type' => 'pcs', 'tax_class' => 'standard', 'status' => 'active', 'price' => 180, 'reorder_point' => 1]);
    StockService::change($s->product->id, null, $s->main->id, 10, 'opening_stock');
    StockService::change($oil->id, null, $s->main->id, 1, 'opening_stock');

    $this->post(route('admin.inventory.transfer'), [
        'from_branch_id' => $s->main->id, 'to_branch_id' => $s->second->id,
        'items' => [
            ['product_id' => $s->product->id, 'quantity' => 4],
            ['product_id' => $oil->id, 'quantity' => 2],
        ],
    ])->assertSessionHasErrors('items.1.quantity');

    expect(level($s->product->id, $s->main->id))->toBe(10);
    expect(level($s->product->id, $s->second->id))->toBe(0);
});

test('a transfer request is created, then approved through StockService', function () {
    $s = stockStore();
    StockService::change($s->product->id, null, $s->main->id, 3, 'opening_stock');

    $this->post(route('admin.inventory.transfer-requests.store'), [
        'product_id' => $s->product->id, 'from_branch_id' => $s->main->id, 'to_branch_id' => $s->second->id, 'quantity' => 5,
    ])->assertSessionHasNoErrors();

    $request = TransferRequest::firstOrFail();
    expect($request->status)->toBe('pending');
    expect($request->requested_by)->toBe($s->owner->id);

    // Only 3 at Main: approval is refused and nothing moves.
    $this->post(route('admin.branches.transfers.approve', $request))->assertSessionHasErrors('status');
    expect($request->fresh()->status)->toBe('pending');
    expect(level($s->product->id, $s->second->id))->toBe(0);

    StockService::change($s->product->id, null, $s->main->id, 2, 'adjustment');
    $this->post(route('admin.branches.transfers.approve', $request))->assertSessionHasNoErrors();
    expect($request->fresh()->status)->toBe('approved');
    expect(level($s->product->id, $s->main->id))->toBe(0);
    expect(level($s->product->id, $s->second->id))->toBe(5);

    // A second click is refused rather than moving stock again.
    $this->post(route('admin.branches.transfers.approve', $request))->assertSessionHasErrors('status');
    expect(StockAudit::mismatches())->toBeEmpty();
});

test('a stock count sets counted quantities and records the differences', function () {
    $s = stockStore();
    $oil = Product::create(['name' => 'Oil', 'sku' => 'OIL', 'unit_type' => 'pcs', 'tax_class' => 'standard', 'status' => 'active', 'price' => 180, 'reorder_point' => 1]);
    StockService::change($s->product->id, null, $s->main->id, 10, 'opening_stock');
    StockService::change($oil->id, null, $s->main->id, 4, 'opening_stock');

    $this->post(route('admin.inventory.counts.store'), [
        'branch_id' => $s->main->id,
        'lines' => [
            ['product_id' => $s->product->id, 'counted' => 8],
            ['product_id' => $oil->id, 'counted' => 4],
        ],
    ])->assertSessionHasNoErrors();

    $count = StockCount::with('items')->firstOrFail();
    expect($count->items)->toHaveCount(2);
    expect($count->items->firstWhere('product_id', $s->product->id)->difference)->toBe(-2);
    expect(level($s->product->id, $s->main->id))->toBe(8);
    expect(StockMovement::where('type', 'stock_count')->count())->toBe(1);
    expect(StockAudit::mismatches())->toBeEmpty();

    $this->post(route('admin.inventory.counts.store'), [
        'branch_id' => $s->main->id,
        'lines' => [
            ['product_id' => $oil->id, 'counted' => 1],
            ['product_id' => $oil->id, 'counted' => 2],
        ],
    ])->assertSessionHasErrors('lines');
});

test('receiving a purchase order adds a batch and refuses more than ordered', function () {
    $s = stockStore();
    $supplier = Supplier::create(['name' => 'Supplier', 'is_active' => true]);
    $po = PurchaseOrder::create([
        'po_number' => 'PO-1', 'supplier_id' => $supplier->id, 'branch_id' => $s->main->id,
        'created_by' => $s->owner->id, 'status' => 'sent', 'order_date' => now(), 'total_amount' => 2500,
    ]);
    $item = PurchaseOrderItem::create([
        'purchase_order_id' => $po->id, 'product_id' => $s->product->id, 'quantity' => 5, 'received_quantity' => 0, 'unit_cost' => 500,
    ]);

    $this->post(route('admin.purchases.orders.receive', $po), [
        'items' => [['item_id' => $item->id, 'quantity' => 6]],
    ])->assertSessionHasErrors('items.0.quantity');
    expect(level($s->product->id, $s->main->id))->toBe(0);

    $this->post(route('admin.purchases.orders.receive', $po), [
        'items' => [['item_id' => $item->id, 'quantity' => 5, 'batch_number' => 'B-77', 'expiry_date' => now()->addYear()->toDateString()]],
    ])->assertSessionHasNoErrors();

    expect(level($s->product->id, $s->main->id))->toBe(5);
    expect($po->fresh()->status)->toBe('received');
    expect((float) $s->product->fresh()->cost_price)->toBe(500.0);
    $batch = ProductBatch::firstOrFail();
    expect($batch->batch_number)->toBe('B-77');
    expect($batch->purchase_order_item_id)->toBe($item->id);
});

test('refunding twice returns the stock only once', function () {
    $s = stockStore();
    StockService::change($s->product->id, null, $s->main->id, 10, 'opening_stock');
    $sale = Sale::create([
        'sale_number' => 'S-1', 'branch_id' => $s->main->id, 'cashier_id' => $s->owner->id,
        'subtotal' => 1300, 'discount_total' => 0, 'tax_total' => 0, 'total' => 1300, 'status' => 'completed', 'sold_at' => now(),
    ]);
    SaleItem::create(['sale_id' => $sale->id, 'product_id' => $s->product->id, 'quantity' => 2, 'unit_price' => 650, 'discount' => 0, 'tax' => 0, 'line_total' => 1300]);
    StockService::change($s->product->id, null, $s->main->id, -2, 'sale');

    $this->post(route('admin.sales.refund', $sale), ['reason' => 'Damaged'])->assertSessionHasNoErrors();
    $this->post(route('admin.sales.refund', $sale), ['reason' => 'Damaged'])->assertSessionHasErrors('status');

    expect(level($s->product->id, $s->main->id))->toBe(10);
    expect(StockMovement::where('type', 'sale_refund')->count())->toBe(1);
});

/* ---------- Catalog, labels, reports ---------- */

test('renaming a brand or unit renames it on products; one in use cannot be deleted', function () {
    $s = stockStore();
    $s->product->update(['brand' => 'Chashi']);
    $brand = Brand::create(['name' => 'Chashi']);
    $pcs = Unit::where('name', 'pcs')->firstOrFail();

    $this->put(route('admin.catalog.update', ['brands', $brand->id]), ['name' => 'Chashi Foods'])->assertSessionHasNoErrors();
    $this->put(route('admin.catalog.update', ['units', $pcs->id]), ['name' => 'piece'])->assertSessionHasNoErrors();

    $product = $s->product->fresh();
    expect($product->brand)->toBe('Chashi Foods');
    expect($product->unit_type)->toBe('piece');

    $this->delete(route('admin.catalog.destroy', ['brands', $brand->id]))->assertSessionHasErrors();
    $this->delete(route('admin.catalog.destroy', ['units', $pcs->id]))->assertSessionHasErrors();
    expect(Brand::count())->toBe(1);

    $this->post(route('admin.catalog.store', 'brands'), ['name' => 'Unused'])->assertSessionHasNoErrors();
    $this->delete(route('admin.catalog.destroy', ['brands', Brand::where('name', 'Unused')->value('id')]))->assertSessionHasNoErrors();
    expect(Brand::where('name', 'Unused')->exists())->toBeFalse();
});

test('a category cannot be moved inside its own child', function () {
    stockStore();
    $this->post(route('admin.catalog.store', 'categories'), ['name' => 'Food'])->assertSessionHasNoErrors();
    $food = ProductCategory::where('name', 'Food')->firstOrFail();
    $this->post(route('admin.catalog.store', 'categories'), ['name' => 'Rice', 'parent_id' => $food->id])->assertSessionHasNoErrors();
    $rice = ProductCategory::where('name', 'Rice')->firstOrFail();

    $this->put(route('admin.catalog.update', ['categories', $food->id]), ['name' => 'Food', 'parent_id' => $rice->id])
        ->assertSessionHasErrors('parent_id');
    expect($food->fresh()->parent_id)->toBeNull();
});

test('a new store starts with the default units', function () {
    stockStore();

    expect(Unit::pluck('name')->sort()->values()->all())->toEqual(collect(Unit::DEFAULTS)->sort()->values()->all());
});

test('the labels page lists the chosen products and variants with their barcodes', function () {
    $s = stockStore();
    $s->product->update(['barcode' => '8901234567890']);

    $this->get(route('admin.products.labels', ['ids' => [$s->product->id]]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Admin/Products/Labels')
            ->where('labels.0.code', '8901234567890')
            ->where('labels.0.name', 'Rice 5kg'));
});

test('profit uses the cost recorded at sale time, and uncosted sales are reported, not guessed (B28)', function () {
    $s = stockStore();
    $sale = Sale::create([
        'sale_number' => 'S-1', 'branch_id' => $s->main->id, 'cashier_id' => $s->owner->id,
        'subtotal' => 1650, 'discount_total' => 0, 'tax_total' => 0, 'total' => 1650, 'status' => 'completed', 'sold_at' => now(),
    ]);
    $oil = Product::create(['name' => 'Oil', 'sku' => 'OIL', 'unit_type' => 'pcs', 'tax_class' => 'standard', 'status' => 'active', 'price' => 350, 'reorder_point' => 1]);
    SaleItem::create(['sale_id' => $sale->id, 'product_id' => $s->product->id, 'quantity' => 2, 'unit_price' => 650, 'unit_cost' => 500, 'discount' => 0, 'tax' => 0, 'line_total' => 1300]);
    SaleItem::create(['sale_id' => $sale->id, 'product_id' => $oil->id, 'quantity' => 1, 'unit_price' => 350, 'discount' => 0, 'tax' => 0, 'line_total' => 350]);

    $this->get(route('admin.reports.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('profitLoss.total_cogs', 1000)
            ->where('profitLoss.uncosted_revenue', 350));
});

test('purchase orders are paged and filtered on the server, and a supplier\'s history loads on its own', function () {
    $s = stockStore();
    $rahim = Supplier::create(['name' => 'Rahim Traders', 'is_active' => true]);
    $karim = Supplier::create(['name' => 'Karim & Sons', 'is_active' => true]);
    foreach (range(1, 55) as $n) {
        PurchaseOrder::create([
            'po_number' => "PO-{$n}", 'supplier_id' => $n <= 3 ? $karim->id : $rahim->id, 'branch_id' => $s->main->id,
            'created_by' => $s->owner->id, 'status' => $n === 1 ? 'sent' : 'draft', 'order_date' => now()->subDays($n), 'total_amount' => 100,
        ]);
    }
    $rahim->payments()->create(['amount' => 50, 'method' => 'cash', 'paid_at' => now()]);

    // The page carries one page of orders, and no catalogue or payments.
    $this->get(route('admin.purchases.index'))->assertInertia(fn ($page) => $page
        ->has('purchaseOrders', 50)
        ->where('pagination.total', 55)
        ->missing('products')
        ->missing('payments'));

    $this->get(route('admin.purchases.index', ['search' => 'karim']))->assertInertia(fn ($page) => $page->has('purchaseOrders', 3));
    $this->get(route('admin.purchases.index', ['status' => 'sent']))->assertInertia(fn ($page) => $page
        ->has('purchaseOrders', 1)->where('purchaseOrders.0.po_number', 'PO-1'));
    $this->get(route('admin.purchases.index', ['status' => 'nonsense']))->assertInertia(fn ($page) => $page->where('pagination.total', 55));

    $history = $this->getJson(route('admin.purchases.suppliers.history', $karim))->assertOk()->json();
    expect($history['orders'])->toHaveCount(3)->and($history['payments'])->toBe([]);
    expect($this->getJson(route('admin.purchases.suppliers.history', $rahim))->json('payments.0.amount'))->toEqual(50);
});

test('the inventory page pages through products with their stock, with or without a status filter', function () {
    $s = stockStore();
    StockService::receive($s->product->id, null, $s->main->id, 1, 400, 'purchase_receipt');
    $tea = Product::create(['name' => 'Tea', 'sku' => 'TEA', 'unit_type' => 'pcs', 'tax_class' => 'standard', 'status' => 'active', 'price' => 10, 'reorder_point' => 0]);
    StockService::receive($tea->id, null, $s->second->id, 30, 5, 'purchase_receipt');

    $this->get(route('admin.inventory.index'))->assertInertia(fn ($page) => $page
        ->where('rows.0.name', 'Rice 5kg')->where('rows.0.stock', 1)->where('rows.0.status', 'low')
        ->where('rows.1.name', 'Tea')->where('rows.1.stock', 30)->where('rows.1.status', 'in_stock')
        ->where('summary.total_stock_value', 550));

    $this->get(route('admin.inventory.index', ['branch' => $s->main->id]))->assertInertia(fn ($page) => $page
        ->where('rows.1.stock', 0)->where('rows.1.status', 'out'));

    $this->get(route('admin.inventory.index', ['status' => 'low']))->assertInertia(fn ($page) => $page
        ->has('rows', 1)->where('rows.0.name', 'Rice 5kg'));
});

test('new purchase orders need an active supplier and an open branch; a draft keeps what it has (B38)', function () {
    $s = stockStore();
    $supplier = Supplier::create(['name' => 'Rahim Traders', 'is_active' => true]);
    $order = fn (array $override = []) => [
        'supplier_id' => $supplier->id, 'branch_id' => $s->main->id, 'status' => 'draft',
        'items' => [['product_id' => $s->product->id, 'quantity' => 2, 'unit_cost' => 500]],
        ...$override,
    ];

    $this->post(route('admin.purchases.orders.store'), $order())->assertSessionHasNoErrors();
    $draft = PurchaseOrder::firstOrFail();

    $supplier->update(['is_active' => false]);
    $s->second->update(['is_active' => false]);

    $this->post(route('admin.purchases.orders.store'), $order())
        ->assertSessionHasErrors(['supplier_id' => 'This supplier is inactive. Reactivate it or choose another.']);
    $this->post(route('admin.purchases.orders.store'), $order(['branch_id' => $s->second->id]))
        ->assertSessionHasErrors(['branch_id' => 'This branch is closed. Choose an open branch.']);
    expect(PurchaseOrder::count())->toBe(1);

    // The draft can still be edited with the supplier it already has, but not moved to a closed branch.
    $this->put(route('admin.purchases.orders.update', $draft), $order(['notes' => 'Call first']))->assertSessionHasNoErrors();
    expect($draft->fresh()->notes)->toBe('Call first');
    $this->put(route('admin.purchases.orders.update', $draft), $order(['branch_id' => $s->second->id]))->assertSessionHasErrors('branch_id');

    // The form is told which branches are closed.
    $this->get(route('admin.purchases.index'))->assertInertia(fn ($page) => $page
        ->where('branches', fn ($branches) => collect($branches)->firstWhere('name', 'Second')['is_active'] === false));
});
