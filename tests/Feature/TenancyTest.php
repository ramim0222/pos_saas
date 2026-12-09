<?php

/*
 * Phase 1: one store must never reach another store's data, by any URL or ID (B1).
 */

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Sale;
use App\Models\StockLevel;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\TransferRequest;
use App\Models\User;
use App\Support\CurrentStore;
use Illuminate\Support\Facades\Route;

/**
 * A store with one of everything, every name tagged so a page that leaks it
 * can be caught with assertDontSee().
 *
 * @return array<string, mixed>
 */
function storeWithData(string $tag): array
{
    $store = Store::factory()->create(['name' => "{$tag} Store"]);

    return CurrentStore::run($store, function () use ($store, $tag) {
        $owner = User::factory()->create(['name' => "{$tag} Owner", 'role' => 'owner']);
        $branch = Branch::create(['name' => "{$tag} Branch", 'is_active' => true]);
        $other = Branch::create(['name' => "{$tag} Second Branch", 'is_active' => true]);
        $owner->branches()->attach([$branch->id, $other->id]);
        $staff = User::factory()->create(['name' => "{$tag} Cashier", 'role' => 'cashier']);

        $product = Product::create([
            'name' => "{$tag} Product", 'sku' => 'SAME-SKU', 'barcode' => '1111111111111',
            'unit_type' => 'pcs', 'tax_class' => 'standard', 'status' => 'active', 'price' => 100, 'reorder_point' => 2,
        ]);
        $variant = ProductVariant::create(['product_id' => $product->id, 'name' => 'Small', 'sku' => 'SAME-SKU-S', 'price' => 50, 'stock' => 0]);
        StockLevel::create(['product_id' => $product->id, 'branch_id' => $branch->id, 'quantity' => 30]);

        $supplier = Supplier::create(['name' => "{$tag} Supplier", 'is_active' => true]);
        $brand = \App\Models\Brand::create(['name' => "{$tag} Brand"]);
        $shift = \App\Models\Shift::create(['branch_id' => $branch->id, 'user_id' => $owner->id, 'opening_float' => 0, 'opened_at' => now()]);
        $held = \App\Models\HeldCart::create(['branch_id' => $branch->id, 'user_id' => $owner->id, 'payload' => ['items' => []]]);
        $po = PurchaseOrder::create([
            'po_number' => 'PO-0001', 'supplier_id' => $supplier->id, 'branch_id' => $branch->id,
            'created_by' => $owner->id, 'status' => 'sent', 'order_date' => now(), 'total_amount' => 500,
        ]);
        $poItem = PurchaseOrderItem::create([
            'purchase_order_id' => $po->id, 'product_id' => $product->id, 'quantity' => 5,
            'received_quantity' => 0, 'unit_cost' => 100,
        ]);

        $group = CustomerGroup::create(['name' => "{$tag} Group", 'discount_percent' => 5]);
        $customer = Customer::create(['name' => "{$tag} Customer", 'phone' => '0170000'.random_int(1000, 9999), 'customer_group_id' => $group->id]);

        $sale = Sale::create([
            'sale_number' => 'INV-0001', 'branch_id' => $branch->id, 'cashier_id' => $owner->id, 'customer_id' => $customer->id,
            'subtotal' => 100, 'discount_total' => 0, 'tax_total' => 0, 'total' => 100, 'status' => 'completed', 'sold_at' => now(),
        ]);

        $transfer = TransferRequest::create([
            'product_id' => $product->id, 'quantity' => 2, 'from_branch_id' => $branch->id,
            'to_branch_id' => $other->id, 'requested_by' => $owner->id, 'status' => 'pending',
        ]);

        Subscription::current();
        $invoice = \App\Models\BillingPayment::create([
            'invoice_number' => "BILL-{$tag}", 'plan' => 'Starter', 'purpose' => 'renewal', 'billing_cycle' => 'monthly',
            'amount' => 999, 'method' => 'bkash', 'status' => 'paid', 'paid_at' => now(),
            'period_start' => now(), 'period_end' => now()->addMonth(), 'transaction_id' => "TRX{$tag}",
        ]);
        $submission = \App\Models\ManualPaymentSubmission::create([
            'user_id' => $owner->id, 'transaction_id' => "MAN{$tag}", 'amount' => 999,
            'screenshot_path' => "manual-payments/{$tag}.png", 'status' => 'pending',
        ]);

        return compact('store', 'owner', 'staff', 'branch', 'other', 'product', 'variant', 'supplier', 'po', 'poItem', 'group', 'customer', 'sale', 'transfer', 'brand', 'shift', 'held', 'invoice', 'submission');
    });
}

beforeEach(function () {
    $this->a = storeWithData('Alpha');
    $this->b = storeWithData('Bravo');
});

test('every admin URL that takes an ID returns 404 for another store\'s record', function () {
    $b = $this->b;
    $params = [
        'branch' => $b['branch'], 'transferRequest' => $b['transfer'], 'group' => $b['group'],
        'customer' => $b['customer'], 'product' => $b['product'], 'purchaseOrder' => $b['po'],
        'supplier' => $b['supplier'], 'sale' => $b['sale'], 'staff' => $b['staff'],
        // Catalog routes take a list type plus an id; store B's brand must 404.
        'type' => 'brands', 'id' => $b['brand'],
        'shift' => $b['shift'], 'heldCart' => $b['held'],
        'payment' => $b['invoice'], 'submission' => $b['submission'],
    ];

    $checked = 0;
    foreach (Route::getRoutes() as $route) {
        // A route whose only parameter is the catalog list type takes no record ID.
        if (! str_starts_with((string) $route->getName(), 'admin.') || array_diff($route->parameterNames(), ['type']) === []) {
            continue;
        }

        $bound = [];
        foreach ($route->parameterNames() as $name) {
            expect(array_key_exists($name, $params))->toBeTrue("No store B record for {{$name}} in {$route->getName()}");
            $bound[$name] = is_object($params[$name]) ? $params[$name]->getKey() : $params[$name];
        }

        $method = collect($route->methods())->reject(fn ($m) => $m === 'HEAD')->first();
        $this->actingAs($this->a['owner'])
            ->call($method, route($route->getName(), $bound))
            ->assertNotFound();
        $checked++;
    }

    expect($checked)->toBeGreaterThan(20);

    // Nothing in store B moved.
    CurrentStore::run($b['store'], function () use ($b) {
        expect(Product::find($b['product']->id))->not->toBeNull();
        expect($b['sale']->fresh()->status)->toBe('completed');
        expect($b['po']->fresh()->status)->toBe('sent');
        expect($b['transfer']->fresh()->status)->toBe('pending');
        expect($b['staff']->fresh()->staff_status)->toBe('active');
        expect($b['branch']->fresh()->is_active)->toBeTrue();
    });
});

test('index pages and exports never show another store\'s data', function () {
    $pages = [
        'admin.dashboard', 'admin.products.index', 'admin.products.export', 'admin.inventory.index',
        'admin.purchases.index', 'admin.sales.index', 'admin.sales.export', 'admin.customers.index',
        'admin.reports.index', 'admin.reports.export', 'admin.staff.index', 'admin.branches.index',
        'admin.billing.index', 'admin.settings.index', 'admin.settings.export',
    ];

    foreach ($pages as $page) {
        $response = $this->actingAs($this->a['owner'])->get(route($page));
        $response->assertOk();

        $base = $response->baseResponse;
        if ($base instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
            // The data export is a ZIP: read every file inside it.
            $zip = new ZipArchive;
            $zip->open($base->getFile()->getPathname());
            $body = '';
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $body .= $zip->getFromIndex($i);
            }
            $zip->close();
            expect($body)->toContain('Alpha');
        } elseif ($base instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
            $body = $response->streamedContent();
        } else {
            $body = $response->getContent();
        }

        foreach (['Bravo Store', 'Bravo Branch', 'Bravo Product', 'Bravo Supplier', 'Bravo Customer', 'Bravo Group', 'Bravo Cashier', 'Bravo Owner'] as $secret) {
            expect($body)->not->toContain($secret, "{$page} leaked {$secret}");
        }
    }
});

test('IDs from another store are rejected in form fields', function () {
    $a = $this->a;
    $b = $this->b;
    $owner = $a['owner'];

    $this->actingAs($owner)->post(route('admin.inventory.adjust'), [
        'product_id' => $b['product']->id, 'branch_id' => $b['branch']->id, 'quantity' => 5, 'reason' => 'count',
    ])->assertSessionHasErrors(['product_id', 'branch_id']);

    $this->actingAs($owner)->post(route('admin.inventory.transfer'), [
        'from_branch_id' => $a['branch']->id, 'to_branch_id' => $b['branch']->id,
        'items' => [['product_id' => $a['product']->id, 'quantity' => 1]],
    ])->assertSessionHasErrors('to_branch_id');

    $this->actingAs($owner)->post(route('admin.purchases.orders.store'), [
        'supplier_id' => $b['supplier']->id, 'branch_id' => $b['branch']->id, 'order_date' => now()->toDateString(),
        'items' => [['product_id' => $b['product']->id, 'quantity' => 1, 'unit_cost' => 10]],
    ])->assertSessionHasErrors(['supplier_id', 'branch_id', 'items.0.product_id']);

    $this->actingAs($owner)->post(route('admin.purchases.orders.receive', $a['po']), [
        'items' => [['item_id' => $b['poItem']->id, 'quantity' => 1]],
    ])->assertSessionHasErrors('items.0.item_id');

    $this->actingAs($owner)->post(route('admin.customers.store'), [
        'name' => 'New', 'phone' => '01999999999', 'customer_group_id' => $b['group']->id,
    ])->assertSessionHasErrors('customer_group_id');

    $this->actingAs($owner)->post(route('admin.staff.invite'), [
        'name' => 'New', 'email' => 'new@example.com', 'role' => 'cashier', 'branch_ids' => [$b['branch']->id],
    ])->assertSessionHasErrors('branch_ids.0');

    $this->actingAs($owner)->put(route('admin.branches.update', $a['branch']), [
        'name' => 'Renamed', 'manager_id' => $b['owner']->id,
    ])->assertSessionHasErrors('manager_id');

    $this->actingAs($owner)->post(route('admin.purchases.suppliers.payments.store', $a['supplier']), [
        'amount' => 10, 'method' => 'cash', 'paid_at' => now()->toDateString(), 'purchase_order_id' => $b['po']->id,
    ])->assertSessionHasErrors('purchase_order_id');
});

test('SKUs, barcodes and document numbers only need to be unique inside a store', function () {
    // Both fixture stores already use SAME-SKU, the same barcode, PO-0001 and INV-0001.
    expect(Product::withoutGlobalScopes()->where('sku', 'SAME-SKU')->count())->toBe(2);

    // Inside one store, a taken SKU is still refused.
    $this->actingAs($this->a['owner'])->post(route('admin.products.store'), [
        'name' => 'Clash', 'sku' => 'SAME-SKU', 'unit_type' => 'pcs', 'tax_class' => 'standard',
        'status' => 'active', 'price' => 10, 'reorder_point' => 0,
    ])->assertSessionHasErrors('sku');
});

test('new records are stamped with the signed-in user\'s store, not one from the request', function () {
    $this->actingAs($this->a['owner'])->post(route('admin.customers.store'), [
        'name' => 'Stamped', 'phone' => '01888888888', 'store_id' => $this->b['store']->id,
    ])->assertSessionHasNoErrors();

    expect(Customer::withoutGlobalScopes()->where('name', 'Stamped')->value('store_id'))->toBe($this->a['store']->id);
});

test('plan limits count only the store\'s own branches and staff', function () {
    $this->actingAs($this->a['owner'])
        ->get(route('admin.branches.index'))
        ->assertInertia(fn ($page) => $page->where('usage.used', 2));

    $this->actingAs($this->a['owner'])
        ->get(route('admin.staff.index'))
        ->assertInertia(fn ($page) => $page->where('usage.used', 2));
});

test('a signed-in user without a store is refused', function () {
    $user = User::factory()->create(['store_id' => null, 'role' => 'owner']);

    $this->actingAs($user)->get(route('admin.products.index'))->assertForbidden();
});
