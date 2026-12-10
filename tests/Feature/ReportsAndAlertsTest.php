<?php

/*
 * Phase 6: reports, dashboard, store settings applied everywhere, alerts,
 * data export and pagination.
 */

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StoreSetting;
use App\Models\User;
use App\Notifications\StoreAlert;
use App\Services\StockService;
use App\Support\Local;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/** A signed-in owner of a Dhaka store with one branch and one product. */
function reportStore(): object
{
    $owner = User::factory()->create(['role' => 'owner']);
    test()->actingAs($owner);

    StoreSetting::current()->fill(['timezone' => 'Asia/Dhaka', 'currency_symbol' => 'Tk', 'currency_code' => 'BDT', 'date_format' => 'Y-m-d'])->save();
    $branch = Branch::create(['name' => 'Main', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Rice 5kg', 'sku' => 'RICE-5', 'unit_type' => 'pcs', 'tax_class' => 'standard',
        'status' => 'active', 'price' => 100, 'cost_price' => 60, 'reorder_point' => 2,
    ]);

    return (object) compact('owner', 'branch', 'product');
}

/** A completed sale of $qty × 100 at the given UTC time, VAT at $rate on top. */
function soldAt(object $s, string $utc, int $qty = 1, float $rate = 0, ?string $number = null): Sale
{
    $net = 100 * $qty;
    $tax = round($net * $rate / 100, 2);
    $sale = Sale::create([
        'sale_number' => $number ?? 'S-'.Str::random(6), 'branch_id' => $s->branch->id, 'cashier_id' => $s->owner->id,
        'subtotal' => $net, 'discount_total' => 0, 'tax_total' => $tax, 'total' => $net + $tax, 'status' => 'completed',
        'sold_at' => Carbon::parse($utc, 'UTC'),
    ]);
    SaleItem::create([
        'sale_id' => $sale->id, 'product_id' => $s->product->id, 'quantity' => $qty, 'unit_price' => 100, 'unit_cost' => 60,
        'discount' => 0, 'tax' => $tax, 'tax_rate' => $rate, 'line_total' => $net,
    ]);

    return $sale;
}

/* ---------- Timezone (B41) ---------- */

test('a day means the store\'s own day: a sale at 1 am Dhaka belongs to that Dhaka date', function () {
    $s = reportStore();
    $this->travelTo(Carbon::parse('2026-12-09 06:00', 'UTC'));

    // 19:00 UTC on the 8th is 01:00 on the 9th in Dhaka.
    soldAt($s, '2026-12-08 19:00');
    // 17:00 UTC on the 8th is 23:00 on the 8th in Dhaka.
    soldAt($s, '2026-12-08 17:00');

    expect(Local::today()->toDateString())->toBe('2026-12-09');

    $this->get(route('admin.sales.index', ['from' => '2026-12-09', 'to' => '2026-12-09']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('summary.total_transactions', 1));

    $this->get(route('admin.sales.index', ['from' => '2026-12-08', 'to' => '2026-12-08']))
        ->assertInertia(fn ($page) => $page->where('summary.total_transactions', 1)
            ->where('sales.0.sold_at', fn ($v) => str_starts_with($v, '2026-12-08')));

    // The dashboard's "today" is the Dhaka day too.
    $this->get(route('admin.dashboard'))
        ->assertInertia(fn ($page) => $page->where('stats.2.id', 'transactions_today')->where('stats.2.value', 1));
});

test('every store page gets the store\'s currency and date format', function () {
    reportStore();

    $this->get(route('admin.dashboard'))
        ->assertInertia(fn ($page) => $page->where('locale.currency_symbol', 'Tk')
            ->where('locale.date_format', 'Y-m-d')
            ->where('locale.timezone', 'Asia/Dhaka'));
});

test('localization settings refuse unknown timezones, date formats and currency codes', function () {
    reportStore();

    $this->post(route('admin.settings.localization'), [
        'currency_symbol' => 'Tk', 'currency_code' => 'TAKA', 'date_format' => 'l jS F', 'timezone' => 'Mars/Olympus',
    ])->assertSessionHasErrors(['currency_code', 'date_format', 'timezone']);

    $this->post(route('admin.settings.localization'), [
        'currency_symbol' => '$', 'currency_code' => 'usd', 'date_format' => 'd/m/Y', 'timezone' => 'America/New_York',
    ])->assertSessionHasNoErrors();

    expect(StoreSetting::current()->fresh()->currency_code)->toBe('USD');
    expect(Local::timezone())->toBe('America/New_York');
});

/* ---------- Reports (B27–B32) ---------- */

test('the VAT report splits collected VAT by rate, less refunds', function () {
    $s = reportStore();
    $this->travelTo(Carbon::parse('2026-12-09 06:00', 'UTC'));

    soldAt($s, '2026-12-09 04:00', 2, 15);   // 200 + 30 VAT
    soldAt($s, '2026-12-09 05:00', 1, 5);    // 100 + 5 VAT
    $refunded = soldAt($s, '2026-12-09 05:30', 2, 15);
    // One of the two units came back.
    $refunded->items()->first()->update(['refunded_quantity' => 1, 'refunded_amount' => 115]);
    $refunded->update(['refunded_total' => 115]);

    $this->get(route('admin.reports.index', ['from' => '2026-12-09', 'to' => '2026-12-09']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('vat.rows.0.rate', 15)
            ->where('vat.rows.0.taxable', 300)
            ->where('vat.rows.0.tax', 45)
            ->where('vat.rows.1.rate', 5)
            ->where('vat.rows.1.tax', 5)
            ->where('vat.total_tax', 50)
            ->where('vat.total_gross', 450));

    $csv = $this->get(route('admin.reports.export', ['from' => '2026-12-09', 'to' => '2026-12-09', 'report' => 'vat']))
        ->assertOk()->streamedContent();
    expect($csv)->toContain('15');
});

test('the dashboard shows today\'s profit and batches about to expire', function () {
    $s = reportStore();
    $this->travelTo(Carbon::parse('2026-12-09 06:00', 'UTC'));
    soldAt($s, '2026-12-09 03:00', 3);       // revenue 300, cost 180

    ProductBatch::create(['product_id' => $s->product->id, 'branch_id' => $s->branch->id, 'batch_number' => 'B-OLD', 'quantity' => 4, 'expiry_date' => '2026-12-12']);
    ProductBatch::create(['product_id' => $s->product->id, 'branch_id' => $s->branch->id, 'batch_number' => 'B-FAR', 'quantity' => 4, 'expiry_date' => '2027-06-01']);
    ProductBatch::create(['product_id' => $s->product->id, 'branch_id' => $s->branch->id, 'batch_number' => 'B-GONE', 'quantity' => 0, 'expiry_date' => '2026-12-10']);

    $this->get(route('admin.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('stats.1.id', 'profit_today')
            ->where('stats.1.value', 120)
            ->has('expiring', 1)
            ->where('expiring.0.batch_number', 'B-OLD')
            ->where('expiring.0.days_left', 3));
});

/* ---------- Alerts (B43) ---------- */

test('a product alerts once when it reaches its reorder point, and again only after a restock', function () {
    $s = reportStore();
    $manager = User::factory()->create(['role' => 'manager']);
    $cashier = User::factory()->create(['role' => 'cashier']);

    StockService::change($s->product->id, null, $s->branch->id, 5, 'opening_stock');
    expect($s->owner->notifications()->count())->toBe(0);

    StockService::change($s->product->id, null, $s->branch->id, -3, 'sale');   // 2: at the reorder point
    StockService::change($s->product->id, null, $s->branch->id, -1, 'sale');   // 1: still low, no repeat

    expect($s->owner->notifications()->count())->toBe(1);
    expect($manager->notifications()->count())->toBe(1);
    expect($cashier->notifications()->count())->toBe(0);
    expect($s->owner->notifications()->first()->data)->toMatchArray(['kind' => 'low_stock', 'title' => 'Low stock: Rice 5kg']);

    StockService::change($s->product->id, null, $s->branch->id, 10, 'adjustment'); // 11: re-armed
    expect($s->product->fresh()->low_stock_alerted_at)->toBeNull();

    StockService::change($s->product->id, null, $s->branch->id, -11, 'sale');      // 0: out of stock
    expect($s->owner->notifications()->count())->toBe(2);
    expect($s->owner->notifications()->get()->pluck('data.title')->all())->toContain('Out of stock: Rice 5kg');
});

test('low-stock alerts email the owner only, and stop when the store turns them off', function () {
    $s = reportStore();
    $manager = User::factory()->create(['role' => 'manager']);
    Notification::fake();

    StockService::change($s->product->id, null, $s->branch->id, 1, 'opening_stock');

    Notification::assertSentTo($s->owner, StoreAlert::class, fn ($n, $channels) => in_array('mail', $channels));
    Notification::assertSentTo($manager, StoreAlert::class, fn ($n, $channels) => $channels === ['database']);

    // Re-arm, turn alerts off, then drop low again: nothing more is sent.
    StockService::change($s->product->id, null, $s->branch->id, 10, 'adjustment');
    StoreSetting::current()->update(['notify_low_stock' => false]);
    StockService::change($s->product->id, null, $s->branch->id, -10, 'sale');

    Notification::assertSentToTimes($s->owner, StoreAlert::class, 1);
});

test('a rolled-back stock change sends no alert', function () {
    $s = reportStore();

    try {
        DB::transaction(function () use ($s) {
            StockService::change($s->product->id, null, $s->branch->id, 1, 'opening_stock');
            throw new RuntimeException('cancelled');
        });
    } catch (RuntimeException) {
    }

    expect($s->owner->notifications()->count())->toBe(0);
});

test('the daily summary goes out once, after 7 am store time, for yesterday', function () {
    $s = reportStore();
    StoreSetting::current()->update(['notify_daily_sales_email' => true]);
    soldAt($s, '2026-12-08 06:00', 2);       // the 8th in Dhaka
    soldAt($s, '2026-12-09 00:30', 5);       // the 9th: not yesterday

    // 06:00 Dhaka on the 9th: too early.
    $this->travelTo(Carbon::parse('2026-12-09 00:00', 'UTC'));
    $this->artisan('reports:daily')->assertSuccessful();
    expect($s->owner->notifications()->count())->toBe(0);

    // 08:00 Dhaka: sent, for the 8th.
    $this->travelTo(Carbon::parse('2026-12-09 02:00', 'UTC'));
    $this->artisan('reports:daily')->assertSuccessful();
    $this->artisan('reports:daily')->assertSuccessful();

    expect($s->owner->notifications()->count())->toBe(1);
    $data = $s->owner->notifications()->first()->data;
    expect($data['kind'])->toBe('daily_summary');
    expect($data['title'])->toContain('Tk 200.00')->toContain('2026-12-08');
    expect(StoreSetting::current()->fresh()->daily_summary_sent_for->toDateString())->toBe('2026-12-08');
});

test('stores that did not ask get no daily summary', function () {
    $s = reportStore();
    $this->travelTo(Carbon::parse('2026-12-09 05:00', 'UTC'));

    $this->artisan('reports:daily')->assertSuccessful();

    expect($s->owner->notifications()->count())->toBe(0);
});

test('the bell opens a notification, marks it read, and never shows someone else\'s', function () {
    $s = reportStore();
    $other = User::factory()->create(['role' => 'manager']);
    $s->owner->notify(new StoreAlert('low_stock', 'Low stock: Rice', 'Down to 1', route('admin.inventory.index')));
    $other->notify(new StoreAlert('low_stock', 'Theirs', 'Not yours'));
    $mine = $s->owner->notifications()->first();
    $theirs = $other->notifications()->first();

    $this->get(route('admin.dashboard'))
        ->assertInertia(fn ($page) => $page->where('notifications.unread', 1)
            ->has('notifications.recent', 1)
            ->where('notifications.recent.0.title', 'Low stock: Rice'));

    $this->post(route('admin.notifications.open', $theirs->id))->assertNotFound();

    $this->post(route('admin.notifications.open', $mine->id))->assertRedirect(route('admin.inventory.index'));
    expect($mine->fresh()->read_at)->not->toBeNull();
    expect($theirs->fresh()->read_at)->toBeNull();

    $s->owner->notify(new StoreAlert('low_stock', 'Another', 'One more'));
    $this->post(route('admin.notifications.read-all'))->assertRedirect();
    expect($s->owner->unreadNotifications()->count())->toBe(0);
});

/* ---------- Export (B43) ---------- */

test('the data export is a ZIP of the store\'s tables without passwords', function () {
    $s = reportStore();
    soldAt($s, '2026-12-08 06:00', 2, 0, 'S-EXPORT');

    $response = $this->get(route('admin.settings.export'))->assertOk();
    expect($response->headers->get('content-type'))->toContain('zip');

    $zip = new ZipArchive;
    expect($zip->open($response->baseResponse->getFile()->getPathname()))->toBeTrue();
    $products = $zip->getFromName('products.csv');
    $sales = $zip->getFromName('sales.csv');
    $staff = $zip->getFromName('staff.csv');
    $readme = $zip->getFromName('README.txt');
    $zip->close();

    expect($products)->toContain('Rice 5kg');
    expect($sales)->toContain('S-EXPORT');
    expect($staff)->toContain($s->owner->email)->not->toContain('password')->not->toContain($s->owner->password);
    expect($readme)->toContain('sales.csv');
    expect(StoreSetting::current()->fresh()->last_exported_at)->not->toBeNull();
});

/* ---------- Pagination (B50) ---------- */

test('sales are paged, but the totals cover the whole range', function () {
    $s = reportStore();
    $this->travelTo(Carbon::parse('2026-12-09 06:00', 'UTC'));
    for ($i = 0; $i < 55; $i++) {
        soldAt($s, '2026-12-09 05:00');
    }

    $this->get(route('admin.sales.index'))
        ->assertInertia(fn ($page) => $page->has('sales', 50)
            ->where('pagination.total', 55)
            ->where('pagination.last_page', 2)
            ->where('summary.total_transactions', 55)
            ->where('summary.total_sales', 5500));

    $this->get(route('admin.sales.index', ['page' => 2]))
        ->assertInertia(fn ($page) => $page->has('sales', 5)->where('pagination.current_page', 2));
});

test('customers are paged and their totals are counted in the database', function () {
    $s = reportStore();
    for ($i = 0; $i < 51; $i++) {
        Customer::create(['name' => sprintf('Customer %02d', $i), 'phone' => '0170000'.sprintf('%04d', $i)]);
    }
    $first = Customer::orderBy('name')->first();
    $sale = soldAt($s, '2026-12-08 06:00', 3);
    $sale->update(['customer_id' => $first->id, 'refunded_total' => 100]);

    $this->get(route('admin.customers.index'))
        ->assertInertia(fn ($page) => $page->has('customers', 50)
            ->where('pagination.total', 51)
            ->where('customers.0.total_orders', 1)
            ->where('customers.0.total_spend', 200));
});

test('the branches page runs a fixed number of queries however many branches there are', function () {
    reportStore();
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('admin.branches.index'))->assertOk();

        return count(DB::getQueryLog());
    };

    $count(); // the first visit also sets up the trial subscription
    $few = $count();
    foreach (range(1, 6) as $i) {
        Branch::create(['name' => "Branch {$i}", 'is_active' => true]);
    }

    expect($count())->toBe($few);
});

test('the product report sends one page of products, those that sold first, and pages on its own', function () {
    $s = reportStore();
    $this->travelTo(Carbon::parse('2026-12-09 06:00', 'UTC'));

    foreach (range(1, 54) as $i) {
        Product::create(['name' => "Item {$i}", 'sku' => "ITEM-{$i}", 'unit_type' => 'pcs', 'tax_class' => 'zero', 'status' => 'active', 'price' => 10, 'reorder_point' => 0]);
    }
    $oil = Product::where('sku', 'ITEM-20')->first();
    $gone = Product::where('sku', 'ITEM-30')->first();

    soldAt($s, '2026-12-09 04:00', 3);    // rice: 3 units, 300
    foreach ([[$oil, 5], [$gone, 9]] as [$product, $qty]) {
        $sale = soldAt($s, '2026-12-09 04:30', 1);
        $sale->items()->first()->update(['product_id' => $product->id, 'quantity' => $qty, 'line_total' => 100 * $qty]);
    }
    // Deleted since it sold: not listed, as before.
    $gone->delete();

    $range = ['from' => '2026-12-09', 'to' => '2026-12-09'];
    $this->get(route('admin.reports.index', $range))->assertInertia(fn ($page) => $page
        ->has('productPerformance.all', 50)
        ->where('productPerformance.all.0.name', 'Item 20')
        ->where('productPerformance.all.0.quantity_sold', 5)
        ->where('productPerformance.all.1.name', 'Rice 5kg')
        ->where('productPerformance.all.2.quantity_sold', 0)
        ->where('productPerformance.pagination.total', 54)
        ->where('productPerformance.pagination.last_page', 2)
        ->where('productPerformance.pagination.from', 1)
        ->where('productPerformance.pagination.to', 50)
        ->where('productPerformance.best_sellers.0.name', 'Item 20')
        ->where('productPerformance.best_sellers.1.name', 'Rice 5kg')
        ->where('productPerformance.worst_sellers.0.quantity_sold', 0)
        ->where('productPerformance.pagination.next_url', fn ($url) => str_contains($url, 'products_page=2') && str_contains($url, 'from=2026-12-09'))
        // A sale at 04:00 UTC is the 9th in Dhaka.
        ->where('profitLoss.trend.0.revenue', 1700)
        // Paging reloads only the products.
        ->reloadOnly('productPerformance', fn ($reload) => $reload->missing('overview')->has('productPerformance')));

    $this->get(route('admin.reports.index', [...$range, 'products_page' => 2]))->assertInertia(fn ($page) => $page
        ->has('productPerformance.all', 4)
        ->where('productPerformance.all', fn ($rows) => collect($rows)->every(fn ($r) => $r['quantity_sold'] === 0 && $r['name'] !== 'Item 30')));
});
