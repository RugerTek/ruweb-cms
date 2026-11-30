<?php

namespace App\Listeners\Odoo;

use App\Events\Shop\OrderPaid;
use App\Events\Shop\OrderPlaced;
use App\Models\Order;
use App\Services\Odoo\Outbox\OdooOutbox;
use App\Shop\Payments\ManualPaymentProvider;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Puts web orders in the Odoo outbox (plans: diseno-odoo.md §4.2), registered by Laravel's listener discovery (one
 * listener per `handle*` method). Only a row is written: the checkout and the payment webhook never wait for Odoo.
 *
 * - OrderPaid → queued (Bancard or any payment confirmed, including a manual one marked paid by the seller).
 * - OrderPlaced with a manual method (bank transfer, cash on delivery) → queued at once when `order_trigger` is
 *   `placed_manual` (default): the seller sees the quotation in Odoo while waiting for the money. With `paid_only` it
 *   waits for OrderPaid. Orders paid online are never sent before being paid.
 *
 * Queueing twice is harmless (one row per order). A failure is logged and never breaks the order or the payment.
 */
final class QueueOrderForOdoo
{
    public function __construct(private readonly OdooOutbox $outbox) {}

    public function handleOrderPaid(OrderPaid $event): void
    {
        $this->queue($event->order);
    }

    public function handleOrderPlaced(OrderPlaced $event): void
    {
        $order = $event->order;
        if (($this->outbox->settings()['order_trigger'] ?? 'placed_manual') !== 'placed_manual' || ! $this->manual($order)) {
            return;
        }
        $this->queue($order);
    }

    private function manual(Order $order): bool
    {
        return $order->paymentMethod()->value('provider') === ManualPaymentProvider::KEY;
    }

    private function queue(Order $order): void
    {
        try {
            $this->outbox->queueOrder($order);
        } catch (Throwable $exception) {
            Log::error('Odoo outbox could not queue an order.', ['order' => $order->id, 'exception' => $exception::class]);
        }
    }
}
