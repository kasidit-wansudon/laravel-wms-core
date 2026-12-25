<?php

namespace WMS\Http;

use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use WMS\Models\PurchaseOrder;
use WMS\Services\PurchaseOrderService;

final class PurchaseOrderController
{
    public function __construct(private readonly PurchaseOrderService $orders) {}

    public function index(Request $request): Paginator
    {
        $filter = $request->validate(['status' => ['string'], 'warehouse_id' => ['integer'], 'supplier_id' => ['integer']]);

        return PurchaseOrder::with('items')->where($filter)->orderByDesc('id')->simplePaginate(50)->withQueryString();
    }

    public function store(Request $request): JsonResponse
    {
        return new JsonResponse($this->orders->create($request->all()), 201);
    }

    public function confirm(PurchaseOrder $order): PurchaseOrder
    {
        $this->orders->confirm($order);

        return $order;
    }

    /** @return array<string, mixed> */
    public function receive(Request $request, PurchaseOrder $order): array
    {
        $data = $request->validate(['delivery_note' => ['required', 'string'], 'lines' => ['required', 'array']]);
        $receipt = $this->orders->receive($order, $data['delivery_note'], $data['lines']);

        return ['receipt' => $receipt, 'order' => $order->load('items')];
    }

    public function cancel(PurchaseOrder $order): PurchaseOrder
    {
        $this->orders->cancel($order);

        return $order;
    }
}
