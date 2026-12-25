<?php

namespace WMS\Http;

use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use WMS\Models\Product;

final class ProductController
{
    public function index(Request $request): Paginator
    {
        $filter = $request->validate(['search' => ['string', 'max:100'], 'is_active' => ['boolean']]);

        return Product::query()
            ->when($filter['search'] ?? null, fn ($query, string $search) => $query
                ->where(fn ($query) => $query->whereLike('sku', "%{$search}%")->orWhereLike('name', "%{$search}%")))
            ->when(isset($filter['is_active']), fn ($query) => $query->where('is_active', (bool) $filter['is_active']))
            ->orderBy('sku')
            ->simplePaginate(50)
            ->withQueryString();
    }

    public function store(Request $request): JsonResponse
    {
        return new JsonResponse(Product::create($request->validate($this->rules('required'))), 201);
    }

    public function show(Product $product): Product
    {
        return $product;
    }

    public function update(Request $request, Product $product): Product
    {
        $product->update($request->validate($this->rules('sometimes', $product)));

        return $product;
    }

    /** @return array<string, mixed> */
    public function inventory(Product $product): array
    {
        $rows = $product->inventory()->with('warehouse')->orderBy('warehouse_id')->get();

        return [
            'product_id' => $product->id,
            'qty_on_hand' => $rows->sum('qty_on_hand'),
            'qty_reserved' => $rows->sum('qty_reserved'),
            'qty_available' => $rows->sum('qty_available'),
            'warehouses' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    private function rules(string $presence, ?Product $product = null): array
    {
        return [
            'sku' => [$presence, 'string', 'max:100', Rule::unique('wms_products')->ignore($product)],
            'name' => [$presence, 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'unit' => ['string', 'max:20'],
            'reorder_point' => ['integer', 'between:0,1000000'],
            'is_active' => ['boolean'],
        ];
    }
}
