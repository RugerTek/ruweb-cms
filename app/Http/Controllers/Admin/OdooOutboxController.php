<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Connectors\Odoo\OdooConnectionOperations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Retry" on an order whose sending to Odoo failed, or "Retry now" on one waiting for its next attempt
 * (resources/views/admin/orders/_odoo-status.blade.php, plans: diseno-odoo.md §4.2). Administrators only
 * (routes/odoo-outbox-admin.php): the order is due at once; the scheduler sends it within a minute, nothing calls Odoo
 * during this request. The same operation as MCP `odoo_retry` (OdooConnectionOperations::retryOrder()).
 */
class OdooOutboxController extends Controller
{
    public function retry(Request $request, Order $order, OdooConnectionOperations $operations): RedirectResponse
    {
        $queued = $operations->retryOrder($request->user(), $order);

        return redirect()->route('admin.orders.show', $order)
            ->with($queued ? 'success' : 'error', __($queued ? 'odoo_outbox.retry_queued' : 'odoo_outbox.retry_not_failed'));
    }
}
