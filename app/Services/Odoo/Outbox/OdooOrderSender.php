<?php

namespace App\Services\Odoo\Outbox;

use App\Contracts\Connectors\OdooClient;
use App\Helpers\MoneyHelper;
use App\Models\OdooLink;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Facades\Lang;

/**
 * Creates one web order in Odoo as a `sale.order` (plans: diseno-odoo.md §2.2 and §4.2). Run by OdooOutbox from the
 * scheduler, never during the checkout. Steps, each safe to repeat:
 *
 * 1. Idempotency: an order whose `client_order_ref` is the site's number already exists (a previous attempt created
 *    it and the answer got lost) → it is paired, not created again. An order cancelled on the site stops here: it is
 *    never created in Odoo (OdooOutbox::ERROR_ORDER_CANCELLED) and one already there is not confirmed.
 * 2. Customer: OdooPartnerResolver (found by email, or created; an existing partner is never edited).
 * 3. Lines: each item's `product.product` through `odoo_links` (variant, or the product of a single-variant
 *    template); an item without a pair is looked up by its SKU (`default_code`) when exactly one Odoo product has it.
 *    Otherwise the order fails as "product not linked": a product is never invented. Taxes are not sent (Odoo puts
 *    the product's own). Shipping becomes a line with the panel's "Shipping product" or, without one, a note line.
 *    The delivery address, payment method and customer notes go in a last note line (`display_type` line_note), never
 *    in the order's `note`: since Odoo 16 that field is the company's «Terms and conditions» printed on the quotation.
 * 4. `confirm_orders` on → `action_confirm` (Odoo then reserves stock and starts its own flow); off (default) → the
 *    order stays a quotation for the seller to confirm. A quotation found in step 1 is confirmed then if still draft.
 * 5. The total Odoo computed is compared with the site's: a difference (taxes not included in the price, shipping
 *    without a product) is a warning on the order, not an error.
 */
final class OdooOrderSender
{
    public const MODEL = 'sale.order';

    /** States of a quotation not confirmed yet. */
    private const QUOTATION_STATES = ['draft', 'sent'];

    public function __construct(private readonly OdooPartnerResolver $partners) {}

    /** @param array<string, mixed> $settings the connector settings */
    public function send(Order $order, OdooClient $client, array $settings): OdooSendResult
    {
        // An order cancelled on the site before it reached Odoo is not created there (nor confirmed, which reserves
        // stock). One a previous attempt already created is only paired.
        $cancelled = $order->status === Order::STATUS_CANCELLED;
        $confirm = ! $cancelled && (bool) ($settings['confirm_orders'] ?? false);

        $existing = $client->searchRead(self::MODEL, [['client_order_ref', '=', $order->number]], ['name', 'state', 'amount_total'], 1, 0, 'id asc');
        if ($existing !== []) {
            $id = (int) $existing[0]['id'];
            if ($confirm && in_array($existing[0]['state'] ?? null, self::QUOTATION_STATES, true)) {
                $client->callMethod(self::MODEL, 'action_confirm', [$id]);
            }

            return $this->result($order, $id, $existing[0]);
        }
        if ($cancelled) {
            throw new OdooOutboxError(OdooOutbox::ERROR_ORDER_CANCELLED);
        }

        $address = $order->shippingAddress;
        $partner = $this->partners->resolve($client, $order->customer_name, $order->customer_email, $order->customer_phone, $address === null ? [] : [
            'street' => $address->address,
            'city' => $address->city,
        ]);

        $values = [
            'partner_id' => $partner,
            'client_order_ref' => $order->number,
            'origin' => 'Ruweb '.$order->number,
            'order_line' => $this->lines($order, $client, $settings),
        ];
        if ($order->placed_at !== null) {
            $values['date_order'] = $order->placed_at->copy()->utc()->format('Y-m-d H:i:s');
        }
        if ((int) ($settings['orders_team_id'] ?? 0) > 0) {
            $values['team_id'] = (int) $settings['orders_team_id'];
        }
        // No salesperson: by default Odoo puts the customer's salesperson or, without one, the creator (the
        // integration user); with a "own documents only" integration user a customer with another salesperson even
        // makes the order lines fail with an access error (verified on Odoo 19). The seller assigns it in Odoo.
        $values['user_id'] = false;

        $id = $client->create(self::MODEL, $values);
        if ($confirm) {
            $client->callMethod(self::MODEL, 'action_confirm', [$id]);
        }
        $created = $client->read(self::MODEL, [$id], ['name', 'state', 'amount_total']);

        return $this->result($order, $id, $created[0] ?? []);
    }

    /** @param array<string, mixed> $record */
    private function result(Order $order, int $id, array $record): OdooSendResult
    {
        $warning = null;
        if (is_numeric($record['amount_total'] ?? null) && (int) round((float) $record['amount_total']) !== $order->total_amount->amount) {
            $warning = OdooOutbox::WARNING_TOTAL_MISMATCH;
        }

        return new OdooSendResult(self::MODEL, $id, is_string($record['name'] ?? null) ? $record['name'] : null, $warning);
    }

    /**
     * `order_line` commands: `[0, 0, values]` per line.
     *
     * @param  array<string, mixed>  $settings
     * @return list<array{0: int, 1: int, 2: array<string, mixed>}>
     */
    private function lines(Order $order, OdooClient $client, array $settings): array
    {
        $lines = [];
        foreach ($order->items as $item) {
            $lines[] = [0, 0, [
                'product_id' => $this->productId($item, $client),
                'name' => $this->itemName($item),
                'product_uom_qty' => $item->quantity,
                'price_unit' => $item->unit_price_amount->amount,
            ]];
        }

        $shipping = $order->shipping_amount->amount;
        if (! $order->isPickup() && $shipping > 0) {
            $name = __('odoo_outbox.shipping_line', ['zone' => (string) ($order->shipping_zone_name ?? '')]);
            $product = (int) ($settings['shipping_product_id'] ?? 0);
            $lines[] = $product > 0
                ? [0, 0, ['product_id' => $product, 'name' => $name, 'product_uom_qty' => 1, 'price_unit' => $shipping]]
                // Odoo requires product, quantity and price empty on a note line: the cost is written in its text.
                : [0, 0, ['display_type' => 'line_note', 'name' => $name.': '.MoneyHelper::format($order->shipping_amount), 'product_uom_qty' => 0, 'price_unit' => 0]];
        }
        $lines[] = [0, 0, ['display_type' => 'line_note', 'name' => $this->note($order), 'product_uom_qty' => 0, 'price_unit' => 0]];

        return $lines;
    }

    private function productId(OrderItem $item, OdooClient $client): int
    {
        [$type, $localId] = $item->variant_id !== null
            ? [OdooLink::LOCAL_VARIANT, $item->variant_id]
            : [OdooLink::LOCAL_PRODUCT, $item->product_id];
        if ($localId !== null) {
            $link = OdooLink::query()->where('odoo_model', 'product.product')->where('local_type', $type)->where('local_id', $localId)->first();
            if ($link !== null) {
                return $link->odoo_id;
            }
        }

        $sku = trim((string) $item->sku);
        if ($sku !== '') {
            $matches = $client->searchRead('product.product', [['default_code', '=', $sku]], ['default_code'], 2);
            if (count($matches) === 1) {
                return (int) $matches[0]['id'];
            }
        }

        throw new OdooOutboxError(OdooOutbox::ERROR_UNLINKED_PRODUCT, trim($item->title.($sku !== '' ? ' ('.$sku.')' : '')));
    }

    private function itemName(OrderItem $item): string
    {
        return collect([$item->title, $item->variant_name])->filter(fn ($part) => filled($part))->implode(' - ');
    }

    /** Text of the last note line, one paragraph per line: delivery, payment method and the customer's notes. */
    private function note(Order $order): string
    {
        $paragraphs = [__('odoo_outbox.note_order', ['number' => $order->number])];

        $delivery = __('odoo_outbox.note_delivery_'.($order->isPickup() ? 'pickup' : 'delivery'));
        $address = $order->shippingAddress;
        if (! $order->isPickup() && $address !== null) {
            $delivery .= ': '.collect([$address->address, $address->city, $address->department])->filter(fn ($part) => filled($part))->implode(', ');
            if (filled($address->reference)) {
                $delivery .= ' ('.$address->reference.')';
            }
        }
        if (! $order->isPickup() && filled($order->shipping_zone_name)) {
            $delivery .= ' · '.__('odoo_outbox.note_zone', ['zone' => $order->shipping_zone_name, 'amount' => MoneyHelper::format($order->shipping_amount)]);
        }
        $paragraphs[] = $delivery;

        $method = Lang::has('checkout.method_'.$order->payment_method_key) ? __('checkout.method_'.$order->payment_method_key) : $order->payment_method_key;
        $paragraphs[] = __('odoo_outbox.note_payment', ['method' => $method, 'status' => __('checkout.status_'.$order->status)]);
        $paragraphs[] = __('odoo_outbox.note_customer', ['name' => $order->customer_name, 'email' => $order->customer_email, 'phone' => (string) $order->customer_phone]);
        if (filled($order->notes)) {
            $paragraphs[] = __('odoo_outbox.note_customer_notes', ['notes' => $order->notes]);
        }

        // A line's name is plain text: Odoo escapes it when it shows or prints the order.
        return implode("\n", $paragraphs);
    }
}
