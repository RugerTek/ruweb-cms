<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\Shop\OrderPlacedCustomer;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * «Copiar enlace del pedido» (Admin > Orders): the order page link for the customer, to send by WhatsApp or by hand
 * when the confirmation email did not go out. It is the very URL of the email (OrderPlacedCustomer::orderUrl(): the
 * random token of the order, in the order's language), so it grants nothing the email does not; it does not expire
 * and works while the catalog is on. Handed out only on request (POST, the panel's JSON fetch), never written into
 * the panel HTML, with `no-store`, and only to whoever may resend the email (OrderPolicy::resend()).
 */
class OrderLinkController extends Controller
{
    public function __invoke(Order $order): JsonResponse
    {
        $this->authorize('resend', $order);

        $url = OrderPlacedCustomer::orderUrl($order);
        $headers = ['Cache-Control' => 'no-store, private'];

        if ($url === null) {
            return response()->json(['url' => null, 'message' => __('order_link.unavailable')], 409, $headers);
        }

        Log::info('Order link copied from the panel.', ['order_id' => $order->id, 'user_id' => auth()->id()]);

        return response()->json(['url' => $url, 'expires' => false, 'message' => __('order_link.copied')], 200, $headers);
    }
}
