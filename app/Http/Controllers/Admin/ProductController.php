<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\PurchaseOrderItem;
use App\Models\SaleItem;
use App\Models\StockLevel;
use App\Models\Unit;
use App\Services\StockService;
use App\Support\Activity;
use App\Support\BranchAccess;
use App\Support\CsvSafe;
use App\Support\StoreRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductController extends Controller
{
    public function index(Request $request): Response
    {
        $query = Product::query();

        if ($search = $request->string('search')->trim()->toString()) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('barcode', 'like', "%{$search}%");
            });
        }

        if ($categoryId = $request->integer('category')) {
            $query->where('category_id', $categoryId);
        }

        if ($brand = $request->string('brand')->trim()->toString()) {
            $query->where('brand', $brand);
        }

        $sort = $request->string('sort', 'name')->toString();
        $direction = $request->string('direction', 'asc')->toString() === 'desc' ? 'desc' : 'asc';
        if (in_array($sort, ['name', 'sku', 'price', 'created_at'], true)) {
            $query->orderBy($sort, $direction);
        }
        $query->orderBy('products.id');

        // Stock status is the product's summed stock (Product::total_stock), filtered
        // in the database so only the page being shown is loaded.
        $stock = '(select coalesce(sum(sl.quantity), 0) from stock_levels as sl where sl.product_id = products.id)';
        match ($request->string('stock_status')->toString()) {
            'out' => $query->whereRaw("{$stock} <= 0"),
            'low' => $query->whereRaw("{$stock} > 0 and {$stock} <= products.reorder_point"),
            'in_stock' => $query->whereRaw("{$stock} > 0 and {$stock} > products.reorder_point"),
            default => null,
        };

        $perPage = 12;
        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $request->integer('page', 1)), $lastPage);

        return Inertia::render('Admin/Products/Index', [
            'products' => $query->with(['category', 'variants', 'images', 'stockLevels.branch'])
                ->forPage($page, $perPage)->get()
                ->map(fn (Product $product) => $this->transform($product)),
            'pagination' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'total' => $total,
                'per_page' => $perPage,
            ],
            'categories' => ProductCategory::orderBy('name')->get(['id', 'name']),
            'brands' => Brand::orderBy('name')->pluck('name'),
            'units' => Unit::orderBy('name')->pluck('name'),
            // Branches this user can put opening stock into.
            'branches' => BranchAccess::branches(activeOnly: true),
            'filters' => $request->only(['search', 'category', 'brand', 'stock_status', 'sort', 'direction']),
        ]);
    }

    /** Printable shelf labels with a Code 128 barcode for the chosen products. */
    public function labels(Request $request): Response
    {
        $ids = collect((array) $request->input('ids', []))->map(fn ($id) => (int) $id)->filter()->unique()->take(500);

        $labels = Product::with('variants')->whereIn('id', $ids)->orderBy('name')->get()
            ->flatMap(fn (Product $p) => $p->variants->isEmpty()
                ? [[
                    'key' => "p{$p->id}",
                    'name' => $p->name,
                    'sku' => $p->sku,
                    'code' => $p->barcode ?: $p->sku,
                    'price' => (float) $p->price,
                ]]
                : $p->variants->map(fn ($v) => [
                    'key' => "v{$v->id}",
                    'name' => "{$p->name} — {$v->name}",
                    'sku' => $v->sku,
                    // Variants have no barcode of their own; the SKU is printed as the code.
                    'code' => $v->sku,
                    'price' => (float) ($v->price ?? $p->price),
                ])->all())
            ->values();

        return Inertia::render('Admin/Products/Labels', [
            'labels' => $labels,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateProduct($request);

        DB::transaction(function () use ($validated, $request) {
            $product = Product::create($this->productAttributes($validated));
            $this->rememberBrand($validated['brand'] ?? null);

            $newVariants = $this->syncVariants($product, $validated['variants'] ?? []);
            $this->storeNewImages($product, $request->file('images', []));

            if ($newVariants->isEmpty()) {
                foreach ($this->activeBranchIds() as $branchId) {
                    $qty = (int) ($validated['branch_stocks'][$branchId] ?? 0);
                    $this->recordOpeningStock($product, null, $branchId, $qty, $request);
                }
            } else {
                $this->recordVariantOpeningStock($product, $newVariants, $validated, $request);
            }
        });

        Activity::log('product.create', "Added product {$validated['name']} ({$validated['sku']})");

        return back()->with('status', 'product-created');
    }

    /**
     * Editing a product never changes stock that already exists: stock only
     * moves through the Inventory, Purchases and Sales flows, each of which
     * writes a stock movement. The only stock this form can add is the opening
     * quantity of a brand-new variant.
     */
    public function update(Request $request, Product $product): RedirectResponse
    {
        $validated = $this->validateProduct($request, $product);

        DB::transaction(function () use ($validated, $request, $product) {
            $product->update($this->productAttributes($validated));
            $this->rememberBrand($validated['brand'] ?? null);

            $newVariants = $this->syncVariants($product, $validated['variants'] ?? []);
            $this->syncExistingImages($product, $validated['existing_images'] ?? []);
            $this->storeNewImages($product, $request->file('images', []));
            $this->recordVariantOpeningStock($product, $newVariants, $validated, $request);
            // Variants and images are partly changed with plain queries; mark the
            // product changed so tills download it again (TillCatalog).
            $product->touch();
        });

        Activity::log('product.update', "Updated product {$product->name}");

        return back()->with('status', 'product-updated');
    }

    /**
     * Products are soft-deleted so sales, purchase and stock history that
     * reference them stay intact. Images are kept for the same reason.
     */
    public function destroy(Product $product): RedirectResponse
    {
        $product->delete();
        Activity::log('product.delete', "Deleted product {$product->name}");

        return back()->with('status', 'product-deleted');
    }

    /**
     * A copy starts with no barcode, fresh SKUs and zero stock: copying stock
     * levels would invent inventory that was never received.
     */
    public function duplicate(Product $product): RedirectResponse
    {
        DB::transaction(function () use ($product) {
            $copy = $product->replicate(['barcode']);
            $copy->name = $product->name.' (Copy)';
            $copy->sku = $this->uniqueSku(Product::class, $product->sku.'-COPY');
            $copy->barcode = null;
            $copy->save();

            foreach ($product->variants as $variant) {
                $copy->variants()->create([
                    'name' => $variant->name,
                    'sku' => $this->uniqueSku(ProductVariant::class, $variant->sku.'-COPY'),
                    'price' => $variant->price,
                    'cost_price' => $variant->cost_price,
                    'attributes' => $variant->attributes,
                ]);
            }
        });

        Activity::log('product.duplicate', "Duplicated product {$product->name}");

        return back()->with('status', 'product-duplicated');
    }

    public function bulkDestroy(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer'],
        ]);

        $deleted = Product::whereIn('id', $validated['ids'])->get()->each->delete();
        Activity::log('product.delete', 'Deleted '.$deleted->count().' products');

        return back()->with('status', 'products-deleted');
    }

    public function bulkUpdateCategory(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer'],
            'category_id' => ['nullable', StoreRule::exists('product_categories')],
        ]);

        Product::whereIn('id', $validated['ids'])->update(['category_id' => $validated['category_id']]);

        return back()->with('status', 'products-updated');
    }

    public function export(Request $request): StreamedResponse
    {
        $products = Product::query()->with(['category', 'stockLevels'])->orderBy('name')->get();

        return response()->streamDownload(function () use ($products) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Name', 'SKU', 'Barcode', 'Category', 'Brand', 'Price', 'Cost', 'Stock', 'Status']);

            foreach ($products as $product) {
                fputcsv($handle, CsvSafe::row([
                    $product->name,
                    $product->sku,
                    $product->barcode,
                    $product->category?->name,
                    $product->brand,
                    $product->price,
                    $product->cost_price,
                    $product->total_stock,
                    $product->status,
                ]));
            }

            fclose($handle);
        }, 'products-export.csv');
    }

    public function import(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', StoreRule::exists('branches')->where('is_active', true)],
            'rows' => ['required', 'array', 'min:1', 'max:2000'],
            'rows.*.name' => ['required', 'string', 'max:255'],
            'rows.*.sku' => ['required', 'string', 'max:255', 'distinct'],
            'rows.*.price' => ['nullable', 'numeric', 'min:0'],
            'rows.*.cost' => ['nullable', 'numeric', 'min:0'],
            'rows.*.brand' => ['nullable', 'string', 'max:60'],
            'rows.*.stock' => ['nullable', 'integer', 'min:0'],
        ], [
            'rows.*.sku.distinct' => 'Row :position repeats a SKU that appears earlier in the file.',
        ]);

        BranchAccess::authorize($validated['branch_id']);

        $created = 0;
        $skipped = 0;

        DB::transaction(function () use ($validated, $request, &$created, &$skipped) {
            foreach ($validated['rows'] as $row) {
                if (Product::withTrashed()->where('sku', $row['sku'])->exists()) {
                    $skipped++;

                    continue;
                }

                $product = Product::create([
                    'name' => $row['name'],
                    'sku' => $row['sku'],
                    'brand' => $row['brand'] ?? null,
                    'price' => $row['price'] ?? 0,
                    'cost_price' => isset($row['cost']) && $row['cost'] !== '' ? $row['cost'] : null,
                    'unit_type' => 'pcs',
                    'tax_class' => 'standard',
                    'status' => 'active',
                    'reorder_point' => 10,
                ]);

                $this->rememberBrand($row['brand'] ?? null);
                $this->recordOpeningStock($product, null, (int) $validated['branch_id'], (int) ($row['stock'] ?? 0), $request);
                $created++;
            }
        });

        Activity::log('product.import', "Imported {$created} products".($skipped ? ", skipped {$skipped}" : ''));

        return back()->with('status', $skipped > 0
            ? "Imported {$created} products. Skipped {$skipped} whose SKU already exists."
            : "Imported {$created} products.");
    }

    private function validateProduct(Request $request, ?Product $product = null): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['required', 'string', 'max:255', StoreRule::unique('products', 'sku')->ignore($product?->id)],
            'barcode' => ['nullable', 'string', 'max:255', StoreRule::unique('products', 'barcode')->ignore($product?->id)],
            'category_id' => ['nullable', StoreRule::exists('product_categories')],
            'brand' => ['nullable', 'string', 'max:60'],
            'unit_type' => ['required', 'string', 'max:50', StoreRule::exists('units', 'name')],
            'tax_class' => ['required', 'string', 'max:50'],
            'description' => ['nullable', 'string'],
            'status' => ['required', 'in:active,inactive'],
            'price' => ['required', 'numeric', 'min:0'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'reorder_point' => ['nullable', 'integer', 'min:0'],
            'branch_stocks' => ['nullable', 'array'],
            'branch_stocks.*' => ['nullable', 'integer', 'min:0'],
            'opening_branch_id' => ['nullable', StoreRule::exists('branches')->where('is_active', true)],
            'variants' => ['nullable', 'array'],
            'variants.*.id' => ['nullable', 'integer'],
            'variants.*.name' => ['required', 'string', 'max:255'],
            'variants.*.sku' => ['required', 'string', 'max:255', 'distinct'],
            'variants.*.price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.cost_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.stock' => ['nullable', 'integer', 'min:0'],
            'variants.*.attributes' => ['nullable', 'array'],
            'existing_images' => ['nullable', 'array'],
            'existing_images.*.id' => ['required', 'integer'],
            'existing_images.*.sort_order' => ['required', 'integer'],
            'images' => ['nullable', 'array'],
            'images.*' => ['image', 'max:4096'],
        ];

        $ownVariantIds = $product ? $product->variants()->pluck('id')->all() : [];
        foreach ((array) $request->input('variants', []) as $index => $variant) {
            $id = $variant['id'] ?? null;
            $rules["variants.$index.sku"][] = StoreRule::unique('product_variants', 'sku')
                ->ignore(in_array((int) $id, $ownVariantIds, true) ? $id : null);
        }

        $validated = $request->validate($rules, [
            'variants.*.sku.distinct' => 'Each variant needs its own SKU.',
            'variants.*.sku.unique' => 'This variant SKU is already used by another product.',
        ]);

        if ($product) {
            $this->guardStockStructureChange($product, $validated['variants'] ?? []);
        }

        return $validated;
    }

    /**
     * Refuse edits that would silently orphan or destroy stock: removing a
     * variant that still holds stock or appears in history, or turning a
     * product that has plain (non-variant) stock into a variant product.
     */
    private function guardStockStructureChange(Product $product, array $submittedVariants): void
    {
        $keptIds = collect($submittedVariants)->pluck('id')->filter()->map(fn ($id) => (int) $id);
        $removed = $product->variants()->whereNotIn('id', $keptIds)->get();

        foreach ($removed as $variant) {
            $stock = (int) StockLevel::where('variant_id', $variant->id)->sum('quantity');
            if ($stock > 0) {
                throw ValidationException::withMessages([
                    'variants' => __('Variant ":variant" still has :count units in stock. Move its stock to 0 in Inventory before removing it.', ['variant' => $variant->name, 'count' => $stock]),
                ]);
            }

            $hasHistory = SaleItem::where('variant_id', $variant->id)->exists()
                || PurchaseOrderItem::where('variant_id', $variant->id)->exists();
            if ($hasHistory) {
                throw ValidationException::withMessages([
                    'variants' => __('Variant ":variant" appears in past sales or purchase orders, so it can\'t be removed.', ['variant' => $variant->name]),
                ]);
            }
        }

        if (! empty($submittedVariants) && $product->variants()->doesntExist()) {
            $plainStock = (int) StockLevel::where('product_id', $product->id)->whereNull('variant_id')->sum('quantity');
            if ($plainStock > 0) {
                throw ValidationException::withMessages([
                    'variants' => __('This product has :count units of stock without a variant. Move that stock to 0 in Inventory before adding variants.', ['count' => $plainStock]),
                ]);
            }
        }
    }

    private function productAttributes(array $validated): array
    {
        return [
            'name' => $validated['name'],
            'sku' => $validated['sku'],
            'barcode' => $validated['barcode'] ?? null,
            'category_id' => $validated['category_id'] ?? null,
            'brand' => $validated['brand'] ?? null,
            'unit_type' => $validated['unit_type'],
            'tax_class' => $validated['tax_class'],
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'],
            'price' => $validated['price'],
            'cost_price' => $validated['cost_price'] ?? null,
            'reorder_point' => $validated['reorder_point'] ?? 10,
        ];
    }

    /**
     * Create/update/remove variants to match the submitted list and return the
     * newly created ones, keyed by variant id, with their requested opening stock.
     */
    private function syncVariants(Product $product, array $variants): Collection
    {
        $existing = $product->variants()->get()->keyBy('id');
        $keepIds = [];
        $created = collect();

        foreach ($variants as $variantData) {
            $attributes = [
                'name' => $variantData['name'],
                'sku' => $variantData['sku'],
                'price' => $variantData['price'] ?? null,
                'cost_price' => $variantData['cost_price'] ?? null,
                'attributes' => $variantData['attributes'] ?? null,
            ];

            $variant = $existing->get((int) ($variantData['id'] ?? 0));

            if ($variant) {
                $variant->update($attributes);
            } else {
                $variant = $product->variants()->create($attributes);
                $created->put($variant->id, (int) ($variantData['stock'] ?? 0));
            }

            $keepIds[] = $variant->id;
        }

        $product->variants()->whereNotIn('id', $keepIds)->delete();

        return $created;
    }

    private function recordVariantOpeningStock(Product $product, Collection $newVariants, array $validated, Request $request): void
    {
        if ($newVariants->filter()->isEmpty()) {
            return;
        }

        $branchId = (int) ($validated['opening_branch_id'] ?? $this->activeBranchIds()->first());

        foreach ($newVariants as $variantId => $qty) {
            $this->recordOpeningStock($product, $variantId, $branchId, $qty, $request);
        }
    }

    private function recordOpeningStock(Product $product, ?int $variantId, int $branchId, int $qty, Request $request): void
    {
        // Opening stock only goes into branches this user works in (the form offers no others).
        if (! $branchId || $qty <= 0 || ! BranchAccess::allows($branchId)) {
            return;
        }

        StockService::change($product->id, $variantId, $branchId, $qty, 'opening_stock', [
            'reason' => 'opening_stock',
            'notes' => 'Opening stock',
        ]);
    }

    /** A brand typed on a product or in an import joins the store's brand list. */
    private function rememberBrand(?string $brand): void
    {
        $brand = trim((string) $brand);
        if ($brand !== '') {
            Brand::firstOrCreate(['name' => mb_substr($brand, 0, 60)]);
        }
    }

    private function activeBranchIds(): Collection
    {
        return BranchAccess::apply(Branch::where('is_active', true), 'id')->orderBy('name')->pluck('id');
    }

    private function uniqueSku(string $model, string $base): string
    {
        do {
            $candidate = $base.'-'.Str::upper(Str::random(4));
        } while ($model::query()->when(method_exists($model, 'withTrashed'), fn ($q) => $q->withTrashed())->where('sku', $candidate)->exists());

        return $candidate;
    }

    private function syncExistingImages(Product $product, array $existingImages): void
    {
        $keepIds = collect($existingImages)->pluck('id')->all();

        $product->images()->whereNotIn('id', $keepIds)->get()->each(function (ProductImage $image) {
            Storage::disk('public')->delete($image->path);
            $image->delete();
        });

        foreach ($existingImages as $imageData) {
            $product->images()->where('id', $imageData['id'])->update(['sort_order' => $imageData['sort_order']]);
        }
    }

    private function storeNewImages(Product $product, array $files): void
    {
        $nextOrder = $product->images()->max('sort_order') + 1;

        foreach ($files as $file) {
            $product->images()->create([
                'path' => $file->store('products', 'public'),
                'sort_order' => $nextOrder++,
            ]);
        }
    }

    private function transform(Product $product): array
    {
        $levels = $product->stockLevels;

        $branchStocks = $levels
            ->whereNull('variant_id')
            ->groupBy('branch_id')
            ->map(fn ($rows) => (int) $rows->sum('quantity'));

        $variantStock = $levels
            ->whereNotNull('variant_id')
            ->groupBy('variant_id')
            ->map(fn ($rows) => (int) $rows->sum('quantity'));

        return [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'category' => $product->category?->only(['id', 'name']),
            'brand' => $product->brand,
            'unit_type' => $product->unit_type,
            'tax_class' => $product->tax_class,
            'description' => $product->description,
            'status' => $product->status,
            'price' => (float) $product->price,
            'cost_price' => $product->cost_price !== null ? (float) $product->cost_price : null,
            'reorder_point' => $product->reorder_point,
            'branch_stocks' => $branchStocks,
            'total_stock' => $product->total_stock,
            'is_low_stock' => $product->is_low_stock,
            'is_out_of_stock' => $product->is_out_of_stock,
            'variants' => $product->variants->map(fn ($v) => [
                'id' => $v->id,
                'name' => $v->name,
                'sku' => $v->sku,
                'price' => $v->price !== null ? (float) $v->price : null,
                'cost_price' => $v->cost_price !== null ? (float) $v->cost_price : null,
                'stock' => $variantStock->get($v->id, 0),
                'attributes' => $v->attributes,
            ]),
            'images' => $product->images->map(fn ($img) => [
                'id' => $img->id,
                'url' => $img->url,
                'sort_order' => $img->sort_order,
            ]),
        ];
    }
}
