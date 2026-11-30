<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Odoo\Outbox\OdooOutbox;
use Illuminate\Http\RedirectResponse;

/**
 * "Retry" on an order whose sending to Odoo failed (resources/views/admin/orders/_odoo-status.blade.php, plans:
 * diseno-odoo.md §4.2). Administrators only (routes/odoo-outbox-admin.php): it puts the order back in the queue; the
 * scheduler sends it within a minute, nothing calls Odoo during this request.
 */
class OdooOutboxController extends Controller
{
    public function retry(Order $order, OdooOutbox $outbox): RedirectResponse
    {
        $entry = $outbox->forOrder($order);
        $queued = $entry !== null && $outbox->retry($entry);

        return redirect()->route('admin.orders.show', $order)
            ->with($queued ? 'success' : 'error', __($queued ? 'odoo_outbox.retry_queued' : 'odoo_outbox.retry_not_failed'));
    }
}
