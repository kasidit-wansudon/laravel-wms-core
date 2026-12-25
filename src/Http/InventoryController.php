<?php

namespace WMS\Http;

use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use WMS\Models\Inventory;
use WMS\Models\StockMovement;
use WMS\Services\InventoryService;

final class InventoryController
{
    private const PRODUCT = ['required', 'integer', 'exists:wms_products,id'];

    private const WAREHOUSE = ['required', 'integer', 'exists:wms_warehouses,id'];

    public function __construct(private readonly InventoryService $inventory) {}

    public function index(Request $request): Paginator
    {
        $filter = $request->validate(['product_id' => ['integer'], 'warehouse_id' => ['integer']]);

        return Inventory::with('product', 'warehouse')
            ->where($filter)
            ->orderBy('product_id')->orderBy('warehouse_id')
            ->simplePaginate(50)
            ->withQueryString();
    }

    public function movements(Request $request): Paginator
    {
        $filter = $request->validate([
            'product_id' => ['integer'],
            'warehouse_id' => ['integer'],
            'movement_type' => ['in:receive,issue,adjust,transfer,reserve,release'],
            'reference' => ['string', 'max:100'],
        ]);

        return StockMovement::where($filter)->orderByDesc('id')->simplePaginate(50)->withQueryString();
    }

    public function lowStock(): Collection
    {
        return $this->inventory->getLowStock();
    }

    public function adjust(Request $request): Response
    {
        $data = $request->validate([
            'product_id' => self::PRODUCT,
            'warehouse_id' => self::WAREHOUSE,
            'quantity' => ['required', 'integer', 'between:-1000000,1000000', 'not_in:0'],
            'note' => ['required', 'string', 'max:500'],
        ]);

        $this->inventory->adjust((int) $data['product_id'], (int) $data['warehouse_id'], (int) $data['quantity'], $data['note']);

        return response()->noContent();
    }

    public function transfer(Request $request): Response
    {
        $data = $request->validate([
            'product_id' => self::PRODUCT,
            'from_warehouse_id' => self::WAREHOUSE,
            'to_warehouse_id' => [...self::WAREHOUSE, Rule::notIn([$request->input('from_warehouse_id')])],
            'quantity' => ['required', 'integer', 'between:1,1000000'],
        ]);

        $this->inventory->transfer(
            (int) $data['product_id'], (int) $data['from_warehouse_id'], (int) $data['to_warehouse_id'], (int) $data['quantity'],
        );

        return response()->noContent();
    }
}
