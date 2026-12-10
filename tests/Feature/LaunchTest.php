<?php

/*
 * Phase 8: launch hardening — security headers, rate limits, health check,
 * browser error reports, backup command guards, legal pages, honest contact
 * details, and the products list paged in the database.
 */

use App\Models\Branch;
use App\Models\Product;
use App\Models\User;
use App\Ops\Backups;
use App\Ops\Health;
use App\Services\StockService;
use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(fn () => RateLimiter::clear('register'));

/* ---------- Security headers ---------- */

test('pages carry security headers and a content security policy whose nonce is on the page\'s scripts', function () {
    config(['app.csp' => true]);

    $response = $this->get('/')->assertOk();

    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    expect($response->headers->get('Permissions-Policy'))->toContain('camera=()');

    $csp = $response->headers->get('Content-Security-Policy');
    expect($csp)->toContain("default-src 'self'")->toContain("object-src 'none'")->toContain("frame-ancestors 'self'");
    preg_match("/'nonce-([^']+)'/", $csp, $m);
    expect($m[1] ?? null)->not->toBeNull();
    expect($response->getContent())->toContain('nonce="'.$m[1].'"');

    // Plain HTTP gets no HSTS; the secure flag decides.
    $response->assertHeaderMissing('Strict-Transport-Security');
});

test('HSTS is sent on HTTPS requests', function () {
    $this->get('https://localhost/')->assertHeader('Strict-Transport-Security');
});

test('the policy can be switched off for local development', function () {
    config(['app.csp' => false]);

    $this->get('/')->assertHeaderMissing('Content-Security-Policy');
});

/* ---------- Rate limits ---------- */

test('registration is limited per address', function () {
    foreach (range(1, 5) as $i) {
        $this->post('/register', ['email' => "bad{$i}"])->assertSessionHasErrors();
    }

    $this->post('/register', ['email' => 'bad6'])->assertStatus(429);
});

test('exports are limited per user', function () {
    $this->actingAs(User::factory()->create(['role' => 'owner']));

    foreach (range(1, 10) as $i) {
        $this->get('/admin/products/export')->assertOk();
    }

    $this->get('/admin/products/export')->assertStatus(429);
});

/* ---------- Health ---------- */

test('health reports each check and fails when the scheduler has stopped', function () {
    config(['backup.enabled' => false, 'monitoring.health_token' => null]);

    $this->getJson('/health')->assertStatus(503)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('checks.database.ok', true)
        ->assertJsonPath('checks.scheduler.ok', false);

    Cache::forever(Health::HEARTBEAT, now()->timestamp);

    $this->getJson('/health')->assertOk()->assertJsonPath('ok', true)->assertHeader('Cache-Control', 'no-store, private');
});

test('with a token set, health is hidden from anyone without it', function () {
    config(['backup.enabled' => false, 'monitoring.health_token' => 'secret-token']);
    Cache::forever(Health::HEARTBEAT, now()->timestamp);

    $this->getJson('/health')->assertNotFound();
    $this->getJson('/health?token=wrong')->assertNotFound();
    $this->getJson('/health?token=secret-token')->assertOk();
});

test('health says when backups are missing', function () {
    config(['backup.enabled' => true, 'backup.verify_database' => null, 'monitoring.health_token' => null]);
    Storage::fake('backups');
    Cache::forever(Health::HEARTBEAT, now()->timestamp);

    $this->getJson('/health')->assertStatus(503)->assertJsonPath('checks.backup.ok', false);
});

/* ---------- Browser errors ---------- */

test('browser errors are logged without anything the visitor typed', function () {
    $user = User::factory()->create(['role' => 'owner']);
    $channel = Mockery::mock();
    $channel->shouldReceive('warning')->once()->withArgs(function ($message, $context) use ($user) {
        return $message === 'TypeError: x is undefined'
            && $context['page'] === '/admin/pos'
            && $context['user'] === $user->id
            && ! array_key_exists('password', $context);
    });
    Log::shouldReceive('channel')->with('browser')->andReturn($channel);

    $this->actingAs($user)->postJson('/client-errors', [
        'message' => 'TypeError: x is undefined',
        'source' => '/build/assets/app.js',
        'line' => 10,
        'page' => '/admin/pos',
        'password' => 'should be dropped',
    ])->assertNoContent();
});

test('browser error reports are validated', function () {
    $this->postJson('/client-errors', ['message' => str_repeat('x', 600)])->assertStatus(422);
});

/* ---------- Backups ---------- */

test('restoring over the live database needs --force', function () {
    $this->artisan('backup:restore', ['backup' => 'dokan-20261201-213000.zip'])
        ->expectsOutputToContain('This would replace the live database')
        ->assertFailed();
});

test('a backup on an unsupported database fails cleanly instead of writing a broken file', function () {
    Storage::fake('backups');

    $this->artisan('backup:run')->expectsOutputToContain('Backups need MySQL or MariaDB')->assertFailed();

    expect(Storage::disk('backups')->allFiles())->toBe([]);
});

/* ---------- Public site ---------- */

test('the terms and privacy pages exist', function () {
    $this->get('/terms')->assertOk()->assertInertia(fn ($page) => $page->component('Front/Legal')->where('doc', 'terms'));
    $this->get('/privacy')->assertOk()->assertInertia(fn ($page) => $page->component('Front/Legal')->where('doc', 'privacy'));
});

test('only contact details that are set are shared, with dialable links', function () {
    config(['contact.email' => 'help@shop.test', 'contact.phone' => null, 'contact.whatsapp' => '+880 1711-123456', 'contact.address' => 'Road 1|Dhaka']);

    $this->get('/contact')->assertInertia(fn ($page) => $page
        ->where('contact.email', 'help@shop.test')
        ->where('contact.phone', null)
        ->where('contact.phone_href', null)
        ->where('contact.whatsapp_href', 'https://wa.me/8801711123456')
        ->where('contact.address', ['Road 1', 'Dhaka']));
});

/* ---------- Products list paged in the database ---------- */

test('the products list filters stock status in the database and pages the result', function () {
    $this->actingAs(User::factory()->create(['role' => 'owner']));
    $branch = Branch::create(['name' => 'Main', 'is_active' => true]);

    $make = function (string $name, int $stock) use ($branch) {
        $p = Product::create(['name' => $name, 'sku' => $name, 'unit_type' => 'pcs', 'tax_class' => 'zero', 'status' => 'active', 'price' => 10, 'reorder_point' => 5]);
        if ($stock) {
            StockService::receive($p->id, null, $branch->id, $stock, 1, 'purchase_receipt');
        }
    };
    foreach (range(1, 14) as $i) {
        $make(sprintf('In %02d', $i), 20);
    }
    $make('Low one', 3);
    $make('Out one', 0);

    $this->get('/admin/products?stock_status=low')->assertInertia(fn ($page) => $page
        ->where('pagination.total', 1)->where('products.0.name', 'Low one'));
    $this->get('/admin/products?stock_status=out')->assertInertia(fn ($page) => $page
        ->where('pagination.total', 1)->where('products.0.name', 'Out one'));
    $this->get('/admin/products?stock_status=in_stock&page=2')->assertInertia(fn ($page) => $page
        ->where('pagination.total', 14)->where('pagination.last_page', 2)->has('products', 2)
        ->where('products.0.name', 'In 13')->where('products.0.total_stock', 20));
});

/* ---------- Off-site copies ---------- */

test('each backup is copied off the server, kept longer, and a failed copy is recorded for health', function () {
    config(['backup.copy_disk' => 'offsite', 'backup.keep_days' => 14, 'backup.copy_keep_days' => 30]);
    Storage::fake('backups');
    Storage::fake('offsite');
    $this->travelTo(Carbon::parse('2026-12-10 21:30', 'UTC'));

    $zip = tempnam(sys_get_temp_dir(), 'bk');
    file_put_contents($zip, str_repeat('backup bytes ', 100));
    $backups = app(Backups::class);
    $copy = fn (string $name) => (fn () => $this->copy($name, $zip))->call($backups);

    // Older copies: one past the 30 days, one inside them.
    Storage::disk('offsite')->put('dokan/dokan-20261101-213000.zip', 'old');
    Storage::disk('offsite')->put('dokan/dokan-20261120-213000.zip', 'kept');

    $result = $copy('dokan/dokan-20261210-213000.zip');
    expect($result['ok'])->toBeTrue()->and($result['pruned'])->toBe(1);
    expect(Storage::disk('offsite')->size('dokan/dokan-20261210-213000.zip'))->toBe(filesize($zip));
    expect($backups->list(copies: true))->toBe(['dokan/dokan-20261120-213000.zip', 'dokan/dokan-20261210-213000.zip']);
    expect(Cache::get(Backups::LAST_COPY)['ok'])->toBeTrue();

    // Storage refuses: recorded, not thrown.
    $broken = Mockery::mock(Filesystem::class);
    $broken->shouldReceive('writeStream')->andThrow(new RuntimeException('access denied'));
    Storage::set('offsite', $broken);
    $failed = $copy('dokan/dokan-20261211-213000.zip');
    expect($failed['ok'])->toBeFalse()->and($failed['error'])->toBe('access denied');

    config(['backup.enabled' => true, 'backup.verify_database' => null, 'monitoring.health_token' => null]);
    Cache::forever(Health::HEARTBEAT, now()->timestamp);
    $this->getJson('/health')->assertJsonPath('checks.backup_copy.ok', false)
        ->assertJsonPath('checks.backup_copy.detail', 'last copy failed: access denied');

    Cache::forever(Backups::LAST_COPY, ['ok' => true, 'at' => now()->subHours(3)->toIso8601String(), 'backup' => 'x']);
    $this->getJson('/health')->assertJsonPath('checks.backup_copy.ok', true)
        ->assertJsonPath('checks.backup_copy.detail', 'latest copy is 3 h old');

    @unlink($zip);
});

test('restoring from the off-site copies needs a copy disk, and lists them', function () {
    config(['backup.copy_disk' => null]);
    $this->artisan('backup:restore', ['--from-copy' => true, '--list' => true])
        ->expectsOutputToContain('No copy disk is set')
        ->assertFailed();

    config(['backup.copy_disk' => 'offsite']);
    Storage::fake('backups');
    Storage::fake('offsite');
    Storage::disk('offsite')->put('dokan/dokan-20261209-213000.zip', 'x');

    $this->artisan('backup:restore', ['--from-copy' => true, '--list' => true])
        ->expectsOutputToContain('dokan/dokan-20261209-213000.zip')
        ->assertSuccessful();
    // Without --from-copy it reads the server's own backups.
    $this->artisan('backup:restore', ['--list' => true])->expectsOutputToContain('No backups yet.')->assertSuccessful();
});
