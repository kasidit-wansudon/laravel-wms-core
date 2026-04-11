# laravel-wms-core

Warehouse Management System core Laravel package. Handles Products, Purchase Orders, Sales Orders, Inventory, and Stock Movements.

[![Laravel](https://img.shields.io/badge/Laravel-11-red)](https://laravel.com)
[![PHP](https://img.shields.io/badge/PHP-8.3-blue)](https://php.net)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

## Features

- Product catalog with variants and SKU management
- Purchase Order (PO) flow: draft → confirmed → received
- Sales Order (SO) flow: pending → picking → shipped → delivered
- Real-time inventory tracking with reservation system
- Stock movement history (every in/out recorded)
- Low-stock alerts via events
- Multi-warehouse support

## Installation

```bash
composer require kasidit-wansudon/laravel-wms-core
php artisan vendor:publish --provider="WMS\WMSServiceProvider"
php artisan migrate
```

## Quick Start

```php
use WMS\Services\InventoryService;
use WMS\Services\SalesOrderService;

// Reserve stock for an order
$inventory = app(InventoryService::class);
$inventory->reserve($productId, $warehouseId, $quantity);

// Create a Sales Order
$soService = app(SalesOrderService::class);
$order = $soService->create([
    'customer_id' => 1,
    'warehouse_id' => 1,
    'items' => [
        ['product_id' => 5, 'quantity' => 2, 'unit_price' => 299.00],
    ],
]);
```

## Database Schema

```sql
CREATE TABLE wms_products (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sku             VARCHAR(100) NOT NULL UNIQUE,
    name            VARCHAR(255) NOT NULL,
    description     TEXT,
    unit            VARCHAR(20)  NOT NULL DEFAULT 'pcs',
    reorder_point   INT          NOT NULL DEFAULT 0,
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    created_at      DATETIME,
    updated_at      DATETIME
) ENGINE=InnoDB;

CREATE TABLE wms_warehouses (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code            VARCHAR(20)  NOT NULL UNIQUE,
    name            VARCHAR(100) NOT NULL,
    address         TEXT,
    is_active       TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE wms_inventory (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id      INT UNSIGNED NOT NULL,
    warehouse_id    INT UNSIGNED NOT NULL,
    qty_on_hand     INT          NOT NULL DEFAULT 0,
    qty_reserved    INT          NOT NULL DEFAULT 0,
    qty_available   INT AS (qty_on_hand - qty_reserved) VIRTUAL,
    updated_at      DATETIME,
    UNIQUE KEY uq_product_warehouse (product_id, warehouse_id),
    FOREIGN KEY (product_id)   REFERENCES wms_products(id),
    FOREIGN KEY (warehouse_id) REFERENCES wms_warehouses(id)
) ENGINE=InnoDB;

CREATE TABLE wms_stock_movements (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id      INT UNSIGNED  NOT NULL,
    warehouse_id    INT UNSIGNED  NOT NULL,
    movement_type   ENUM('receive','issue','adjust','transfer','reserve','release') NOT NULL,
    quantity        INT           NOT NULL,
    reference_type  VARCHAR(50),
    reference_id    INT UNSIGNED,
    note            VARCHAR(500),
    created_by      INT UNSIGNED,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_product_warehouse (product_id, warehouse_id),
    INDEX idx_reference (reference_type, reference_id)
) ENGINE=InnoDB;

CREATE TABLE wms_purchase_orders (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    po_number       VARCHAR(50)  NOT NULL UNIQUE,
    supplier_id     INT UNSIGNED,
    warehouse_id    INT UNSIGNED NOT NULL,
    status          ENUM('draft','confirmed','partial','received','cancelled') NOT NULL DEFAULT 'draft',
    expected_date   DATE,
    total_amount    DECIMAL(15,2),
    note            TEXT,
    created_by      INT UNSIGNED,
    created_at      DATETIME,
    updated_at      DATETIME,
    FOREIGN KEY (warehouse_id) REFERENCES wms_warehouses(id)
) ENGINE=InnoDB;

CREATE TABLE wms_purchase_order_items (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    po_id           INT UNSIGNED NOT NULL,
    product_id      INT UNSIGNED NOT NULL,
    qty_ordered     INT          NOT NULL,
    qty_received    INT          NOT NULL DEFAULT 0,
    unit_cost       DECIMAL(15,2),
    FOREIGN KEY (po_id)        REFERENCES wms_purchase_orders(id),
    FOREIGN KEY (product_id)   REFERENCES wms_products(id)
) ENGINE=InnoDB;

CREATE TABLE wms_sales_orders (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    so_number       VARCHAR(50)  NOT NULL UNIQUE,
    customer_id     INT UNSIGNED,
    warehouse_id    INT UNSIGNED NOT NULL,
    status          ENUM('pending','confirmed','picking','packed','shipped','delivered','cancelled') NOT NULL DEFAULT 'pending',
    shipping_address TEXT,
    total_amount    DECIMAL(15,2),
    shipped_at      DATETIME,
    delivered_at    DATETIME,
    created_at      DATETIME,
    updated_at      DATETIME
) ENGINE=InnoDB;

CREATE TABLE wms_sales_order_items (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    so_id           INT UNSIGNED NOT NULL,
    product_id      INT UNSIGNED NOT NULL,
    qty_ordered     INT          NOT NULL,
    qty_shipped     INT          NOT NULL DEFAULT 0,
    unit_price      DECIMAL(15,2),
    FOREIGN KEY (so_id)        REFERENCES wms_sales_orders(id),
    FOREIGN KEY (product_id)   REFERENCES wms_products(id)
) ENGINE=InnoDB;
```

## API Reference

### Products

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/wms/products` | List products (paginated) |
| POST | `/api/wms/products` | Create product |
| GET | `/api/wms/products/{id}` | Get product detail |
| PUT | `/api/wms/products/{id}` | Update product |
| GET | `/api/wms/products/{id}/inventory` | Get stock across warehouses |

### Inventory

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/wms/inventory` | List inventory |
| POST | `/api/wms/inventory/adjust` | Stock adjustment |
| POST | `/api/wms/inventory/transfer` | Transfer between warehouses |
| GET | `/api/wms/inventory/movements` | Stock movement history |
| GET | `/api/wms/inventory/low-stock` | Products below reorder point |

### Purchase Orders

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/wms/purchase-orders` | List POs |
| POST | `/api/wms/purchase-orders` | Create PO |
| POST | `/api/wms/purchase-orders/{id}/confirm` | Confirm PO |
| POST | `/api/wms/purchase-orders/{id}/receive` | Receive goods |
| POST | `/api/wms/purchase-orders/{id}/cancel` | Cancel PO |

### Sales Orders

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/wms/sales-orders` | List SOs |
| POST | `/api/wms/sales-orders` | Create SO |
| POST | `/api/wms/sales-orders/{id}/confirm` | Confirm & reserve stock |
| POST | `/api/wms/sales-orders/{id}/ship` | Mark as shipped |
| POST | `/api/wms/sales-orders/{id}/deliver` | Mark as delivered |
| POST | `/api/wms/sales-orders/{id}/cancel` | Cancel & release stock |

## Service Methods

```php
// InventoryService
$service->reserve(int $productId, int $warehouseId, int $qty): void
$service->release(int $productId, int $warehouseId, int $qty): void
$service->adjust(int $productId, int $warehouseId, int $qty, string $note): void
$service->transfer(int $productId, int $fromWarehouse, int $toWarehouse, int $qty): void
$service->getAvailable(int $productId, int $warehouseId): int
$service->getLowStock(): Collection

// SalesOrderService
$service->create(array $data): SalesOrder
$service->confirm(SalesOrder $so): void
$service->ship(SalesOrder $so): void
$service->deliver(SalesOrder $so): void
$service->cancel(SalesOrder $so): void
```

## Events

| Event | Fired When |
|-------|-----------|
| `StockLow` | qty_available < reorder_point |
| `POReceived` | Purchase order fully received |
| `SOShipped` | Sales order shipped |
| `StockAdjusted` | Manual adjustment made |

## Project Structure

```
laravel-wms-core/
├── src/
│   ├── Models/
│   ├── Services/
│   ├── Http/Controllers/
│   ├── Events/
│   ├── Repositories/
│   └── Providers/WMSServiceProvider.php
├── database/migrations/
├── routes/api.php
└── tests/
```

## Related Projects

- [laravel-audit-trail](https://github.com/kasidit-wansudon/laravel-audit-trail)
- [laravel-report-builder](https://github.com/kasidit-wansudon/laravel-report-builder)

## License

MIT
