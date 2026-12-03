<?php

use App\Http\Controllers\Admin\OdooConnectorController;
use Illuminate\Support\Facades\Route;

/*
 * Admin > Connectors > Odoo (plans: diseno-odoo.md §7), required from routes/connectors-admin.php inside the
 * `role:admin` group (prefix `admin`, names `admin.`). The detail itself is `admin.connectors.show` with `odoo`
 * (ConnectorController::show() hands it to OdooConnectorController::show()); activate/deactivate are the generic ones.
 */
Route::prefix('connectors/odoo')->name('connectors.odoo.')->group(function () {
    Route::put('connection', [OdooConnectorController::class, 'updateConnection'])->middleware('throttle:10,1')->name('connection');
    Route::post('test', [OdooConnectorController::class, 'test'])->middleware('throttle:6,1')->name('test');
    Route::put('features', [OdooConnectorController::class, 'updateFeatures'])->name('features');
    Route::post('sync', [OdooConnectorController::class, 'sync'])->middleware('throttle:6,1')->name('sync');
    Route::post('retry', [OdooConnectorController::class, 'retry'])->middleware('throttle:6,1')->name('retry');
    Route::post('rematch', [OdooConnectorController::class, 'rematch'])->middleware('throttle:6,1')->name('rematch');
});
