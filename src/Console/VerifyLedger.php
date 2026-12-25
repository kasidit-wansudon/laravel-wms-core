<?php

namespace WMS\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Adds up the whole ledger and compares it with the running totals and the open reservations. */
final class VerifyLedger extends Command
{
    protected $signature = 'wms:verify';

    protected $description = 'Compare the running stock totals with the sum of all movements';

    public function handle(): int
    {
        $stock = ['product_id', 'warehouse_id'];
        $holder = [...$stock, 'reference'];

        $problems = collect([
            ...$this->compare('wms_inventory', 'qty_on_hand', 'on_hand_change', $stock),
            ...$this->compare('wms_inventory', 'qty_reserved', 'reserved_change', $stock),
            ...$this->compare('wms_reservations', 'quantity', 'reserved_change', $holder),
        ]);

        if ($problems->isEmpty()) {
            $this->info('The ledger and the totals agree.');

            return self::SUCCESS;
        }

        $this->table(['Total', 'Product', 'Warehouse', 'Reference', 'Stored', 'Ledger'], $problems->all());

        return self::FAILURE;
    }

    /**
     * One statement for both sides, so that a movement booked while this runs cannot look like an error.
     *
     * @param  list<string>  $keys
     * @return Collection<int, array<string, mixed>>
     */
    private function compare(string $table, string $total, string $change, array $keys): Collection
    {
        $ledger = DB::table('wms_stock_movements')->select($keys)->selectRaw("SUM({$change}) AS ledger, 0 AS kept")->groupBy($keys);
        $stored = DB::table($table)->select($keys)->selectRaw("0 AS ledger, {$total} AS kept");

        return DB::query()->fromSub($ledger->unionAll($stored), 'sides')
            ->select($keys)
            ->selectRaw('SUM(ledger) AS ledger, SUM(kept) AS kept')
            ->groupBy($keys)
            ->havingRaw('SUM(ledger) <> SUM(kept)')
            ->orderBy('product_id')->orderBy('warehouse_id')
            ->get()
            ->map(fn (object $row) => [
                "{$table}.{$total}", $row->product_id, $row->warehouse_id, $row->reference ?? '', $row->kept, $row->ledger,
            ]);
    }
}
