<?php

namespace WMS\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use WMS\Events\POReceived;
use WMS\Exceptions\DeliveryMismatch;
use WMS\Exceptions\InvalidTransition;
use WMS\Models\PurchaseOrder;
use WMS\Models\Receipt;

final class PurchaseOrderService
{
    public function __construct(private readonly InventoryService $inventory) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data): PurchaseOrder
    {
        return OrderDraft::store(PurchaseOrder::class, 'PO', 'unit_cost', ['created_by' => Auth::id()] + $data, [
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'expected_date' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:1000'],
            'created_by' => ['nullable'],
        ]);
    }

    public function confirm(PurchaseOrder $po): void
    {
        $this->setStatus($po, ['draft'], 'confirmed');
    }

    /** What has already arrived stays in stock; the rest is no longer expected. */
    public function cancel(PurchaseOrder $po): void
    {
        $this->setStatus($po, ['draft', 'confirmed', 'partial'], 'cancelled');
    }

    /**
     * Books one delivery, which may be only a part of the order. The supplier's delivery note makes
     * the call repeatable: the same note with the same lines returns the first receipt and moves
     * nothing, the same note with other lines is refused.
     *
     * @param  list<array{product_id: int, quantity: int}>  $lines
     */
    public function receive(PurchaseOrder $po, string $deliveryNote, array $lines): Receipt
    {
        $valid = Validator::make(['delivery_note' => $deliveryNote, 'lines' => $lines], [
            'delivery_note' => ['required', 'string', 'max:100'],
            'lines' => ['required', 'array', 'list', 'max:200'],
            'lines.*.product_id' => ['required', 'integer', 'distinct'],
            'lines.*.quantity' => ['required', 'integer', 'between:1,1000000'],
        ])->validate();

        $arrived = [];
        foreach ($valid['lines'] as $line) {
            $arrived[(int) $line['product_id']] = (int) $line['quantity'];
        }
        ksort($arrived); // same order of locks for everybody

        $receipt = DB::transaction(function () use ($po, $deliveryNote, $arrived) {
            $order = PurchaseOrder::lockForUpdate()->findOrFail($po->getKey());
            $known = $order->receipts()->where('delivery_note', $deliveryNote)->first();

            if ($known !== null) {
                // == and not ===, because MySQL and PostgreSQL may store the keys in another order.
                return $known->lines == $arrived
                    ? $known
                    : throw new DeliveryMismatch("Delivery note {$deliveryNote} was already booked with other quantities.");
            }

            if (! in_array($order->status, ['confirmed', 'partial'], true)) {
                throw new InvalidTransition($order->po_number, $order->status, 'received');
            }

            $items = $order->items()->lockForUpdate()->get()->keyBy('product_id');

            foreach ($arrived as $productId => $quantity) {
                $item = $items->get($productId)
                    ?? throw new DeliveryMismatch("Product {$productId} is not on {$order->po_number}.");
                $open = $item->qty_ordered - $item->qty_received;

                if ($quantity > $open) {
                    throw new DeliveryMismatch("Product {$productId}: {$quantity} arrived, only {$open} are still open on {$order->po_number}.");
                }

                $item->update(['qty_received' => $item->qty_received + $quantity]);
                $this->inventory->receive($productId, $order->warehouse_id, $quantity, "po:{$order->id}");
            }

            $complete = $items->every(fn ($item) => $item->qty_received === $item->qty_ordered);
            $order->update(['status' => $complete ? 'received' : 'partial']);

            if ($complete) {
                event(new POReceived($order));
            }

            return $order->receipts()->create([
                'delivery_note' => $deliveryNote,
                'lines' => $arrived,
                'created_by' => Auth::id(),
            ]);
        }, InventoryService::ATTEMPTS);

        $po->refresh();

        return $receipt;
    }

    /** @param  list<string>  $from */
    private function setStatus(PurchaseOrder $po, array $from, string $to): void
    {
        DB::transaction(function () use ($po, $from, $to) {
            $order = PurchaseOrder::lockForUpdate()->findOrFail($po->getKey());

            if (! in_array($order->status, $from, true)) {
                throw new InvalidTransition($order->po_number, $order->status, $to);
            }

            $order->update(['status' => $to]);
        }, InventoryService::ATTEMPTS);

        $po->refresh();
    }
}
