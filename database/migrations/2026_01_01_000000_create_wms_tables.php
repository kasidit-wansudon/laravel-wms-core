<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The usual collations of MySQL take "cart:aB" and "cart:Ab" for the same owner.
        $exact = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) ? 'utf8mb4_bin' : null;

        Schema::create('wms_products', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 100)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('unit', 20)->default('pcs');
            $table->unsignedInteger('reorder_point')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('wms_warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 100);
            $table->text('address')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // The ledger. Rows are only ever added.
        Schema::create('wms_stock_movements', function (Blueprint $table) use ($exact) {
            $table->id();
            $table->foreignId('product_id')->constrained('wms_products');
            $table->foreignId('warehouse_id')->constrained('wms_warehouses');
            $table->string('movement_type', 20);
            $table->bigInteger('on_hand_change');
            $table->bigInteger('reserved_change');
            $table->bigInteger('on_hand_after');
            $table->bigInteger('reserved_after');
            $table->string('reference', 100)->collation($exact)->default('')->index();
            $table->string('note', 500)->nullable();
            $table->string('created_by', 64)->nullable();
            $table->timestamp('created_at');
            $table->index(['product_id', 'warehouse_id', 'id']);
        });

        // Running totals of the ledger, kept in the same transaction as each movement.
        Schema::create('wms_inventory', function (Blueprint $table) {
            $table->foreignId('product_id')->constrained('wms_products');
            $table->foreignId('warehouse_id')->constrained('wms_warehouses');
            $table->bigInteger('qty_on_hand')->default(0);
            $table->bigInteger('qty_reserved')->default(0);
            $table->bigInteger('qty_available')->storedAs('qty_on_hand - qty_reserved');
            $table->timestamp('updated_at')->nullable();
            $table->primary(['product_id', 'warehouse_id']);
        });

        // Who holds the reserved part. An empty reference is a reservation without an owner.
        Schema::create('wms_reservations', function (Blueprint $table) use ($exact) {
            $table->foreignId('product_id')->constrained('wms_products');
            $table->foreignId('warehouse_id')->constrained('wms_warehouses');
            $table->string('reference', 100)->collation($exact)->default('');
            $table->bigInteger('quantity');
            $table->primary(['product_id', 'warehouse_id', 'reference']);
        });

        Schema::create('wms_purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->string('po_number', 50)->unique();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->foreignId('warehouse_id')->constrained('wms_warehouses');
            $table->string('status', 20)->default('draft')->index();
            $table->date('expected_date')->nullable();
            $table->decimal('total_amount', 19, 2);
            $table->text('note')->nullable();
            $table->string('created_by', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('wms_purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('po_id')->constrained('wms_purchase_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('wms_products');
            $table->unsignedInteger('qty_ordered');
            $table->unsignedInteger('qty_received')->default(0);
            $table->decimal('unit_cost', 15, 2);
            $table->unique(['po_id', 'product_id']);
        });

        Schema::create('wms_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('po_id')->constrained('wms_purchase_orders');
            $table->string('delivery_note', 100);
            $table->json('lines');
            $table->string('created_by', 64)->nullable();
            $table->timestamp('created_at');
            $table->unique(['po_id', 'delivery_note']);
        });

        Schema::create('wms_sales_orders', function (Blueprint $table) {
            $table->id();
            $table->string('so_number', 50)->unique();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->foreignId('warehouse_id')->constrained('wms_warehouses');
            $table->string('status', 20)->default('pending')->index();
            $table->text('shipping_address')->nullable();
            $table->decimal('total_amount', 19, 2);
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
        });

        Schema::create('wms_sales_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('so_id')->constrained('wms_sales_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('wms_products');
            $table->unsignedInteger('qty_ordered');
            $table->decimal('unit_price', 15, 2);
            $table->unique(['so_id', 'product_id']);
        });
    }

    public function down(): void
    {
        foreach ([
            'wms_sales_order_items', 'wms_sales_orders', 'wms_receipts', 'wms_purchase_order_items',
            'wms_purchase_orders', 'wms_reservations', 'wms_inventory', 'wms_stock_movements',
            'wms_warehouses', 'wms_products',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
