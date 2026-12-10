<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Support\Activity;
use App\Support\StoreRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The store's categories, brands and units of sale. Products keep the brand
 * and unit as text, so renaming one here renames it on every product.
 */
class CatalogController extends Controller
{
    public const TYPES = ['categories', 'brands', 'units'];

    private const LABELS = ['categories' => 'category', 'brands' => 'brand', 'units' => 'unit'];

    public function index(): Response
    {
        $productCounts = fn (string $column) => Product::query()->whereNotNull($column)
            ->groupBy($column)->selectRaw("{$column} as k, count(*) as n")->pluck('n', 'k');

        $byCategory = $productCounts('category_id');
        $byBrand = $productCounts('brand');
        $byUnit = $productCounts('unit_type');

        $categories = ProductCategory::orderBy('name')->get(['id', 'name', 'parent_id']);

        return Inertia::render('Admin/Catalog/Index', [
            'categories' => $categories->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'parent_id' => $c->parent_id,
                'parent' => $categories->firstWhere('id', $c->parent_id)?->name,
                'products' => (int) $byCategory->get($c->id, 0),
            ]),
            'brands' => Brand::orderBy('name')->get(['id', 'name'])->map(fn ($b) => [
                'id' => $b->id, 'name' => $b->name, 'products' => (int) $byBrand->get($b->name, 0),
            ]),
            'units' => Unit::orderBy('name')->get(['id', 'name'])->map(fn ($u) => [
                'id' => $u->id, 'name' => $u->name, 'products' => (int) $byUnit->get($u->name, 0),
            ]),
        ]);
    }

    public function store(Request $request, string $type): RedirectResponse
    {
        $validated = $this->validateEntry($request, $type);

        $model = match ($type) {
            'categories' => ProductCategory::create([
                'name' => $validated['name'],
                'slug' => $this->uniqueSlug($validated['name']),
                'parent_id' => $validated['parent_id'] ?? null,
            ]),
            'brands' => Brand::create(['name' => $validated['name']]),
            'units' => Unit::create(['name' => $validated['name']]),
        };

        Activity::log("catalog.{$type}.create", 'Added '.self::LABELS[$type]." {$model->name}");

        return back()->with('status', ucfirst(self::LABELS[$type])." \"{$model->name}\" added.");
    }

    public function update(Request $request, string $type, int $id): RedirectResponse
    {
        $model = $this->find($type, $id);
        $validated = $this->validateEntry($request, $type, $model);
        $old = $model->name;

        DB::transaction(function () use ($type, $model, $validated, $old) {
            if ($type === 'categories') {
                $this->guardParent($model, $validated['parent_id'] ?? null);
                $model->update(['name' => $validated['name'], 'parent_id' => $validated['parent_id'] ?? null]);

                return;
            }

            $model->update(['name' => $validated['name']]);
            $column = $type === 'brands' ? 'brand' : 'unit_type';
            Product::withTrashed()->where($column, $old)->update([$column => $validated['name']]);
        });

        Activity::log("catalog.{$type}.update", 'Renamed '.self::LABELS[$type]." {$old} to {$validated['name']}");

        return back()->with('status', ucfirst(self::LABELS[$type]).' saved.');
    }

    public function destroy(string $type, int $id): RedirectResponse
    {
        $model = $this->find($type, $id);

        if ($type === 'categories') {
            // Its products become uncategorised and its sub-categories move to the top level.
            $model->delete();
        } else {
            $column = $type === 'brands' ? 'brand' : 'unit_type';
            $inUse = Product::withTrashed()->where($column, $model->name)->count();
            if ($inUse > 0) {
                throw ValidationException::withMessages(['name' => __(':count product(s) use ":name". Change them first, or rename this :kind instead.', ['count' => $inUse, 'name' => $model->name, 'kind' => __(self::LABELS[$type])])]);
            }
            if ($type === 'units' && Unit::count() <= 1) {
                throw ValidationException::withMessages(['name' => __('Keep at least one unit: every product needs one.')]);
            }
            $model->delete();
        }

        Activity::log("catalog.{$type}.delete", 'Deleted '.self::LABELS[$type]." {$model->name}");

        return back()->with('status', ucfirst(self::LABELS[$type])." \"{$model->name}\" deleted.");
    }

    private function find(string $type, int $id): Model
    {
        // Global store scope: another store's ID is simply not found (404).
        return match ($type) {
            'categories' => ProductCategory::findOrFail($id),
            'brands' => Brand::findOrFail($id),
            'units' => Unit::findOrFail($id),
        };
    }

    private function validateEntry(Request $request, string $type, ?Model $model = null): array
    {
        $table = $type === 'categories' ? 'product_categories' : $type;

        $rules = [
            'name' => ['required', 'string', 'max:'.($type === 'categories' ? 100 : 60), StoreRule::unique($table, 'name')->ignore($model?->id)],
        ];
        if ($type === 'categories') {
            $rules['parent_id'] = ['nullable', StoreRule::exists('product_categories')];
        }

        return $request->validate($rules, ['name.unique' => 'That name is already in the list.']);
    }

    /** A category can't sit under itself or under one of its own sub-categories. */
    private function guardParent(ProductCategory $category, ?int $parentId): void
    {
        while ($parentId) {
            if ($parentId === $category->id) {
                throw ValidationException::withMessages(['parent_id' => __('A category can\'t be placed inside itself or one of its sub-categories.')]);
            }
            $parentId = ProductCategory::whereKey($parentId)->value('parent_id');
        }
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'category';
        $slug = $base;
        $n = 2;
        while (ProductCategory::where('slug', $slug)->exists()) {
            $slug = "{$base}-{$n}";
            $n++;
        }

        return $slug;
    }
}
