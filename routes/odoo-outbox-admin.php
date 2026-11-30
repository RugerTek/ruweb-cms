<?php

/*
 * Odoo outbox actions on orders (plans: diseno-odoo.md §4.2), meant to be required from routes/shop-checkout-admin.php
 * next to the other order actions (authenticated admin group, prefix `admin`, names `admin.*`, EnsureShopCatalog).
 * Administrators only: putting an order back in the queue to Odoo is a decision about the client's ERP.
 */

use App\Http\Controllers\Admin\OdooOutboxController;
use Illuminate\Support\Facades\Route;

Route::middleware('role:admin')->group(function () {
    Route::post('orders/{order}/odoo/retry', [OdooOutboxController::class, 'retry'])->whereNumber('order')->name('orders.odoo-retry');
});
