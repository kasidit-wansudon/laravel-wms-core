<?php

namespace WMS\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Validates and stores what purchase orders and sales orders have in common. */
final class OrderDraft
{
    /**
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $extraRules  fields that only this kind of order has
     */
    public static function store(string $model, string $prefix, string $price, array $data, array $extraRules): Model
    {
        $active = fn (string $table) => Rule::exists($table, 'id')->where('is_active', true);

        $valid = Validator::make($data, [
            'warehouse_id' => ['required', 'integer', $active('wms_warehouses')],
            'items' => ['required', 'array', 'list', 'max:200'],
            'items.*.product_id' => ['required', 'integer', 'distinct', $active('wms_products')],
            'items.*.quantity' => ['required', 'integer', 'between:1,1000000'],
            "items.*.{$price}" => ['required', 'numeric', 'decimal:0,2', 'between:0,9999999.99'],
        ] + $extraRules)->validate();

        // Whole cents, because adding decimals as floats drifts.
        $cents = collect($valid['items'])->sum(fn (array $item) => (int) $item['quantity'] * (int) round($item[$price] * 100));

        return DB::transaction(function () use ($model, $prefix, $price, $valid, $cents) {
            $number = strtolower($prefix).'_number';

            $order = new $model(array_diff_key($valid, ['items' => 0]));
            $order->total_amount = sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
            $order->{$number} = (string) Str::ulid();
            $order->save();
            $order->update([$number => sprintf('%s-%06d', $prefix, $order->getKey())]);

            foreach ($valid['items'] as $item) {
                $order->items()->create([
                    'product_id' => $item['product_id'],
                    'qty_ordered' => $item['quantity'],
                    $price => $item[$price],
                ]);
            }

            return $order->refresh()->load('items');
        });
    }
}
