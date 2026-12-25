<?php

namespace WMS\Http;

use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use WMS\Models\SalesOrder;
use WMS\Services\SalesOrderService;

final class SalesOrderController
{
    public function __construct(private readonly SalesOrderService $orders) {}

    public function index(Request $request): Paginator
    {
        $filter = $request->validate(['status' => ['string'], 'warehouse_id' => ['integer'], 'customer_id' => ['integer']]);

        return SalesOrder::with('items')->where($filter)->orderByDesc('id')->simplePaginate(50)->withQueryString();
    }

    public function store(Request $request): JsonResponse
    {
        return new JsonResponse($this->orders->create($request->all()), 201);
    }

    public function confirm(SalesOrder $order): SalesOrder
    {
        $this->orders->confirm($order);

        return $order;
    }

    public function ship(SalesOrder $order): SalesOrder
    {
        $this->orders->ship($order);

        return $order;
    }

    public function deliver(SalesOrder $order): SalesOrder
    {
        $this->orders->deliver($order);

        return $order;
    }

    public function cancel(SalesOrder $order): SalesOrder
    {
        $this->orders->cancel($order);

        return $order;
    }
}
