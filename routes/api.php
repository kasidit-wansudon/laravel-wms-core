<?php

use Illuminate\Support\Facades\Route;
use WMS\Http\InventoryController;
use WMS\Http\ProductController;
use WMS\Http\PurchaseOrderController;
use WMS\Http\SalesOrderController;

// Prefix and guard come from config/wms.php.

Route::where(['product' => '[0-9]{1,18}', 'order' => '[0-9]{1,18}'])->group(function () {
    Route::middleware('can:wms.view')->group(function () {
        Route::get('products', [ProductController::class, 'index']);
        Route::get('products/{product}', [ProductController::class, 'show']);
        Route::get('products/{product}/inventory', [ProductController::class, 'inventory']);
        Route::get('inventory', [InventoryController::class, 'index']);
        Route::get('inventory/movements', [InventoryController::class, 'movements']);
        Route::get('inventory/low-stock', [InventoryController::class, 'lowStock']);
        Route::get('purchase-orders', [PurchaseOrderController::class, 'index']);
        Route::get('sales-orders', [SalesOrderController::class, 'index']);
    });

    Route::middleware('can:wms.operate')->group(function () {
        Route::post('products', [ProductController::class, 'store']);
        Route::put('products/{product}', [ProductController::class, 'update']);
        Route::post('inventory/adjust', [InventoryController::class, 'adjust']);
        Route::post('inventory/transfer', [InventoryController::class, 'transfer']);

        Route::post('purchase-orders', [PurchaseOrderController::class, 'store']);
        Route::post('purchase-orders/{order}/confirm', [PurchaseOrderController::class, 'confirm']);
        Route::post('purchase-orders/{order}/receive', [PurchaseOrderController::class, 'receive']);
        Route::post('purchase-orders/{order}/cancel', [PurchaseOrderController::class, 'cancel']);

        Route::post('sales-orders', [SalesOrderController::class, 'store']);
        Route::post('sales-orders/{order}/confirm', [SalesOrderController::class, 'confirm']);
        Route::post('sales-orders/{order}/ship', [SalesOrderController::class, 'ship']);
        Route::post('sales-orders/{order}/deliver', [SalesOrderController::class, 'deliver']);
        Route::post('sales-orders/{order}/cancel', [SalesOrderController::class, 'cancel']);
    });
});
