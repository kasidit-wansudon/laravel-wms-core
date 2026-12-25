# laravel-wms-core

Stock for Laravel applications: products, warehouses, purchase orders that arrive in parts, sales orders that reserve what they sell, and one ledger row for every piece that moves.

The hard part of a warehouse is not the tables. It is twenty people selling the last eight lamps in the same second, a scanner that sends a delivery twice, and two transfers that cross each other. That is what this package is built and tested for.

```
php examples/flash_sale.php

SO-000003  sold out  Product 1: 1 requested, 0 available in warehouse 1.
SO-000004  confirmed
...
Ledger of LAMP-01
  receive   +8 on hand  +0 reserved  ->  8 / 0   po:1
  reserve   +0 on hand  +1 reserved  ->  8 / 1   so:14
...
  issue     -1 on hand  -1 reserved  ->  0 / 0   so:20

Left: 0
The ledger and the totals agree.
```

The example starts twenty PHP processes, one per customer, against one SQLite file.

## Install

PHP 8.2 or newer, Laravel 11.36, 12 or 13. The package is not on Packagist:

```bash
composer config repositories.wms vcs https://github.com/kasidit-wansudon/laravel-wms-core
composer require kasidit-wansudon/laravel-wms-core:dev-main
php artisan migrate
```

It creates ten tables, all with the prefix `wms_`.

## Quick start

```php
use WMS\Exceptions\InsufficientStock;
use WMS\Models\{Product, Warehouse};
use WMS\Services\{InventoryService, PurchaseOrderService, SalesOrderService};

$north = Warehouse::create(['code' => 'NORTH', 'name' => 'North hall']);
$tea = Product::create(['sku' => 'TEA-100', 'name' => 'Green tea', 'reorder_point' => 10]);

$purchasing = app(PurchaseOrderService::class);
$po = $purchasing->create(['warehouse_id' => $north->id, 'items' => [
    ['product_id' => $tea->id, 'quantity' => 40, 'unit_cost' => '1.20'],
]]);
$purchasing->confirm($po);
$purchasing->receive($po, 'DN-1', [['product_id' => $tea->id, 'quantity' => 25]]);   // status: partial

$sales = app(SalesOrderService::class);
$order = $sales->create(['warehouse_id' => $north->id, 'customer_id' => 1, 'items' => [
    ['product_id' => $tea->id, 'quantity' => 18, 'unit_price' => '2.99'],
]]);

try {
    $sales->confirm($order);      // reserves every line or none
    $sales->ship($order);         // the goods leave the stock
} catch (InsufficientStock $e) {
    // $e->productId, $e->requested, $e->available
}

app(InventoryService::class)->getAvailable($tea->id, $north->id);   // 7
```

## How it stays correct

- **The rule is in the UPDATE.** Stock changes with `UPDATE … SET qty = qty - n WHERE qty_on_hand - n >= qty_reserved - m`. The database decides who gets the last piece. No value is read first and trusted later.
- **Ledger and total in one transaction.** `wms_stock_movements` gets a row with the change and the totals after it, `wms_inventory` holds the running total. `php artisan wms:verify` adds up the whole ledger, compares, and ends with exit code 1 if they differ.
- **Reservations have an owner.** An order can only release or ship what was reserved under its own reference, `so:14` for example.
- **Order steps are read under a lock.** Two people who click *ship* produce one shipment and one `InvalidTransition`.
- **The delivery note makes receiving repeatable.** The same note with the same lines returns the first receipt; with other lines it is refused.
- **Locks are always taken in the same order**, product by product and warehouse by warehouse. If the database still finds a deadlock, the step is tried again, up to five times.

## Orders

| | |
|---|---|
| Sales | `pending` → `confirmed` (reserved) → `shipped` → `delivered`; `cancelled` until shipped |
| Purchasing | `draft` → `confirmed` → `partial` → `received`; `cancelled` until received, what has arrived stays |

A step that does not fit throws `InvalidTransition`. An order or a delivery that makes no sense throws Laravel's `ValidationException`, from the services as well as over HTTP.

## Services

```php
// InventoryService. $reference names the owner of a reservation, up to 100 characters, '' for nobody.
// Zero or a negative quantity is an InvalidArgumentException.
reserve(int $productId, int $warehouseId, int $qty, string $reference = ''): void
release(int $productId, int $warehouseId, int $qty, string $reference = ''): void
issue(int $productId, int $warehouseId, int $qty, string $reference = ''): void     // out of a reservation
receive(int $productId, int $warehouseId, int $qty, string $reference = ''): void
adjust(int $productId, int $warehouseId, int $qty, string $note): void              // up or down
transfer(int $productId, int $fromWarehouse, int $toWarehouse, int $qty): void
getAvailable(int $productId, int $warehouseId): int
getLowStock(): Collection

// SalesOrderService: create(array $data), then confirm, ship, deliver, cancel (SalesOrder $so): void
// PurchaseOrderService: create(array $data), then confirm, cancel (PurchaseOrder $po): void and
receive(PurchaseOrder $po, string $deliveryNote, array $lines): Receipt
```

Events, sent after the transaction has been committed: `StockLow` (once when the available quantity falls below the reorder point), `StockAdjusted`, `POReceived` (order complete), `SOShipped`.

## HTTP API

Below `/api/wms`. Reading needs the Gate ability `wms.view`, every change needs `wms.operate`. **Both are denied until you define them:**

```php
// AppServiceProvider::boot()
Gate::define('wms.view', fn (User $user) => $user->is_staff);
Gate::define('wms.operate', fn (User $user) => $user->works_in_warehouse);
```

Then publish the config and set your guard, for example `'middleware' => ['api', 'auth:sanctum']`. The default `auth` uses the session guard, and the `api` group has no session, so it answers 401 until you do.

```bash
php artisan vendor:publish --tag=wms-config
```

| | |
|---|---|
| `GET POST` | `products`, `GET PUT products/{id}`, `GET products/{id}/inventory` |
| `GET` | `inventory`, `inventory/movements`, `inventory/low-stock` |
| `POST` | `inventory/adjust` (`product_id`, `warehouse_id`, `quantity`, `note`) |
| `POST` | `inventory/transfer` (`product_id`, `from_warehouse_id`, `to_warehouse_id`, `quantity`) |
| `GET POST` | `purchase-orders`, `POST purchase-orders/{id}/confirm`, `/receive` (`delivery_note`, `lines`), `/cancel` |
| `GET POST` | `sales-orders`, `POST sales-orders/{id}/confirm`, `/ship`, `/deliver`, `/cancel` |

409 means that the stock or the status does not allow it, 422 that the input is wrong.

## Limits

- One product is one SKU. Variants, lots, serial numbers, bins and expiry dates are not modelled.
- A sales order leaves one warehouse in one shipment. There are no picking or packing steps.
- Goods that are reserved cannot be written off or moved. Cancel an order first.
- Warehouses are created in code, there is no endpoint for them. Supplier and customer ids are stored and not checked, those tables are yours.
- Low stock is reported per warehouse where the product has been at least once.
- A ledger row cannot be saved or deleted through its model. An update query or plain SQL gets past that: `wms:verify` finds a changed quantity, it does not know who did it.
- Many processes on SQLite need `busy_timeout`, `journal_mode => WAL` and `transaction_mode => IMMEDIATE` in the connection, as in the example. `transaction_mode` works from Laravel 12 with PHP 8.4 on. Below that a request can fail with `database is locked`, and the race tests are skipped on SQLite.

## Tests

```bash
composer install
composer test
```

The race tests start up to twelve processes per test; on SQLite the whole suite takes about 20 seconds. Without settings it runs on a SQLite file; with `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` in the environment on your server. **It empties that database.**

What was run:

| PHP | Laravel | Database |
|---|---|---|
| 8.2 | 11.36.0, 12.78 | SQLite, MySQL 8.4 |
| 8.3 | 11.36.0, 13.49 | SQLite, MySQL 8.4 |
| 8.4, 8.5 | 11, 12 and 13 | SQLite, some also PostgreSQL 14 and MySQL 9.6 |

To repeat a run with the oldest Laravel:

```bash
composer update --with laravel/framework:11.36.0 --with symfony/console:~7.3.0
composer test
```

The second limit is for Laravel itself: releases this old cannot run their commands with Symfony Console 7.4.

## License

[MIT](LICENSE)
