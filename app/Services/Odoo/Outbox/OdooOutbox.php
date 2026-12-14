<?php

namespace App\Services\Odoo\Outbox;

use App\Connectors\ConnectorRegistry;
use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Odoo\OdooErrorReason;
use App\Connectors\Odoo\OdooException;
use App\Connectors\Odoo\OdooFeature;
use App\Contracts\Connectors\OdooClient;
use App\Models\ContactSubmission;
use App\Models\Locale;
use App\Models\OdooOutboxEntry;
use App\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Traits\Localizable;
use Throwable;

/**
 * The queue of what the site creates in Odoo (plans: diseno-odoo.md §4.2–4.3): orders (`sale.order`) and contact form
 * submissions (`crm.lead`), one `odoo_outbox` row each (App\Models\OdooOutboxEntry, unique per kind + local id).
 *
 * - queueOrder()/queueLead() only write that row, so they are safe inside a visitor's request or a payment webhook:
 *   nothing here calls Odoo while a customer waits.
 * - run(), from `odoo:send-outbox` every minute, sends the due rows in batches of `cms.odoo.outbox_batch_size` until
 *   `cms.odoo.run_seconds` are spent, each one holding LOCK (shared with «Volver a emparejar»). Each row is claimed
 *   first (pending → sending) so two overlapping runs never send it twice; a row left in `sending` by a run that died
 *   goes back to pending after STALE_SENDING_MINUTES, and the senders look the record up in Odoo before creating it
 *   again, so a cut response never duplicates it.
 * - Odoo down, slow or answering garbage (OdooErrorReason::retryable()) → the row waits `cms.odoo.retry_minutes`
 *   (1, 5, 15, 60, 240…) and is tried again, up to `cms.odoo.max_attempts`; then, or at once for anything a person must
 *   fix (credentials, a product without its Odoo pair, values Odoo rejects), it stays `failed` with a sanitized message
 *   until someone presses "Retry" (retry(), retryFailed()).
 * - Rows of a feature that is switched off (or of a connector turned off) stay pending, untouched, until it is on again.
 */
final class OdooOutbox
{
    use Localizable;

    /** Minutes after which a row still `sending` is considered abandoned by a run that died. */
    public const STALE_SENDING_MINUTES = 10;

    /**
     * Held while one row is sent (from the claim to the saved result) and by «Volver a emparejar»
     * (OdooConnectionOperations::rematch()), so a send that started against the previous Odoo cannot save its id after
     * the rematch forgot them, nor bring back the customer link it created there.
     */
    public const LOCK = 'odoo:outbox-send';

    /** error_reason of the site's own failures (the others are OdooErrorReason values). */
    public const ERROR_UNLINKED_PRODUCT = 'unlinked_product';

    public const ERROR_MISSING_RECORD = 'missing_record';

    /** The order was cancelled on the site before it reached Odoo: it is not created there. */
    public const ERROR_ORDER_CANCELLED = 'order_cancelled';

    public const ERROR_UNEXPECTED = 'unexpected';

    /** warning of a sent order whose total in Odoo differs from the site's (taxes, shipping without a product). */
    public const WARNING_TOTAL_MISMATCH = 'total_mismatch';

    /**
     * warning of a row sent to a previous Odoo database (OdooConnectionOperations::rematch()): it stays `sent`, so it is
     * never sent to the new one, without the id that only meant something there (`odoo_name` keeps its reference).
     */
    public const WARNING_PREVIOUS_DATABASE = 'previous_database';

    /** Longest error_detail kept. */
    public const DETAIL_LIMIT = 500;

    public function __construct(private readonly ConnectorRegistry $registry) {}

    /** Whether $feature is on: the connector active, its connection saved and the feature's switch on. */
    public function featureEnabled(OdooFeature $feature): bool
    {
        $record = $this->registry->record(OdooConnector::KEY);
        if ($record === null || ! $record->enabled || $this->registry->unmet(OdooConnector::KEY) !== []) {
            return false;
        }

        return (bool) ($this->registry->settings(OdooConnector::KEY)[$feature->setting()] ?? false);
    }

    /** @return array<string, mixed> */
    public function settings(): array
    {
        return $this->registry->settings(OdooConnector::KEY);
    }

    /** Queue $order (once: queueing it again returns the same row). Null while the Orders feature is off. */
    public function queueOrder(Order $order): ?OdooOutboxEntry
    {
        if (! $this->featureEnabled(OdooFeature::Orders)) {
            return null;
        }

        return $this->queue(OdooOutboxEntry::KIND_ORDER, (int) $order->getKey(), (string) $order->number);
    }

    /**
     * Queue a form submission when the Leads feature is on and $form is one of `lead_forms` (`all` or a comma
     * separated list of `cms.forms` keys).
     */
    public function queueLead(string $form, Model $submission): ?OdooOutboxEntry
    {
        if (! $submission instanceof ContactSubmission || ! $this->featureEnabled(OdooFeature::Leads) || ! $this->leadForm($form)) {
            return null;
        }

        return $this->queue(OdooOutboxEntry::KIND_LEAD, (int) $submission->getKey(), $form.'#'.$submission->getKey());
    }

    public function forOrder(Order $order): ?OdooOutboxEntry
    {
        return OdooOutboxEntry::query()->where('kind', OdooOutboxEntry::KIND_ORDER)->where('local_id', $order->getKey())->first();
    }

    /**
     * Send the due rows until the batch or the time runs out.
     *
     * @return array{sent: int, retrying: int, failed: int}
     */
    public function run(?int $seconds = null, ?int $batch = null): array
    {
        $deadline = microtime(true) + max(1, $seconds ?? (int) config('cms.odoo.run_seconds', 40));
        $batch = max(1, $batch ?? (int) config('cms.odoo.outbox_batch_size', 10));
        $counts = ['sent' => 0, 'retrying' => 0, 'failed' => 0];

        $this->releaseStale();
        $kinds = $this->enabledKinds();
        if ($kinds === []) {
            return $counts;
        }

        $entries = OdooOutboxEntry::query()->due()->whereIn('kind', $kinds)
            ->orderByRaw('next_attempt_at is not null')->orderBy('next_attempt_at')->orderBy('id')
            ->limit($batch)->get();
        foreach ($entries as $entry) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $outcome = $this->send($entry);
            if ($outcome !== null) {
                $counts[$outcome]++;
            }
        }

        return $counts;
    }

    /**
     * Send one row now, holding LOCK. Returns sent, retrying or failed; null when another run had already claimed it
     * or a «Volver a emparejar» is going on (the row stays pending for the next run).
     *
     * @return 'sent'|'retrying'|'failed'|null
     */
    public function send(OdooOutboxEntry $entry): ?string
    {
        $lock = Cache::lock(self::LOCK, self::STALE_SENDING_MINUTES * 60);
        if (! $lock->get()) {
            return null;
        }
        try {
            return $this->claim($entry) ? $this->deliver($entry) : null;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return 'sent'|'retrying'|'failed'
     */
    private function deliver(OdooOutboxEntry $entry): string
    {
        try {
            // What is written into Odoo (order note, lead texts) is in the site's base language, for the seller.
            $result = $this->withLocale(Locale::baseCode(), fn (): OdooSendResult => match ($entry->kind) {
                OdooOutboxEntry::KIND_ORDER => app(OdooOrderSender::class)->send($this->order($entry), $this->client(), $this->settings()),
                OdooOutboxEntry::KIND_LEAD => app(OdooLeadSender::class)->send($this->submission($entry), $this->client(), $this->settings()),
                default => throw new OdooOutboxError(self::ERROR_UNEXPECTED, 'Unknown kind '.$entry->kind),
            });
        } catch (OdooException $exception) {
            return $this->fail($entry, $exception->reason->value, $exception->detail, $exception->reason->retryable());
        } catch (OdooOutboxError $exception) {
            return $this->fail($entry, $exception->reason, $exception->detail, false);
        } catch (Throwable $exception) {
            // A bug or a database hiccup of the site: kept out of the visitor's sight, logged with its class only.
            Log::error('Odoo outbox could not send an entry.', ['entry' => $entry->id, 'exception' => $exception::class]);

            return $this->fail($entry, self::ERROR_UNEXPECTED, '', true);
        }

        $entry->forceFill([
            'status' => OdooOutboxEntry::STATUS_SENT,
            'next_attempt_at' => null,
            'error_reason' => null,
            'error_detail' => null,
            'warning' => $result->warning,
            'odoo_model' => $result->model,
            'odoo_id' => $result->id,
            'odoo_name' => $result->name !== null ? mb_substr($result->name, 0, 64) : null,
            'sent_at' => now(),
        ])->save();

        return 'sent';
    }

    /**
     * "Retry": a failed row goes back to the queue with a fresh count of attempts; a pending row waiting for a later
     * attempt ("Retry now", Odoo is back) is due at once, keeping its attempts. False when there is nothing to retry
     * (sent, sending, or already due).
     */
    public function retry(OdooOutboxEntry $entry): bool
    {
        $failed = OdooOutboxEntry::query()->whereKey($entry->getKey())->where('status', OdooOutboxEntry::STATUS_FAILED)->update([
            'status' => OdooOutboxEntry::STATUS_PENDING,
            'attempts' => 0,
            'next_attempt_at' => null,
            'updated_at' => now(),
        ]) === 1;

        return $failed || OdooOutboxEntry::query()->whereKey($entry->getKey())->where('status', OdooOutboxEntry::STATUS_PENDING)
            ->where('next_attempt_at', '>', now())
            ->update(['next_attempt_at' => now(), 'updated_at' => now()]) === 1;
    }

    /** Whether "Retry now" applies: pending and waiting for an attempt later than now. */
    public static function waiting(OdooOutboxEntry $entry): bool
    {
        return $entry->status === OdooOutboxEntry::STATUS_PENDING && $entry->next_attempt_at !== null && $entry->next_attempt_at->isFuture();
    }

    /** "Retry errors" of the card: every failed row back to the queue. Returns how many. */
    public function retryFailed(): int
    {
        return OdooOutboxEntry::query()->where('status', OdooOutboxEntry::STATUS_FAILED)->update([
            'status' => OdooOutboxEntry::STATUS_PENDING,
            'attempts' => 0,
            'next_attempt_at' => null,
            'updated_at' => now(),
        ]);
    }

    /**
     * Pending and failed rows, for the connector card and MCP.
     *
     * @return array{pending: int, failed: int}
     */
    public function counts(): array
    {
        $counts = OdooOutboxEntry::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'pending' => (int) ($counts[OdooOutboxEntry::STATUS_PENDING] ?? 0) + (int) ($counts[OdooOutboxEntry::STATUS_SENDING] ?? 0),
            'failed' => (int) ($counts[OdooOutboxEntry::STATUS_FAILED] ?? 0),
        ];
    }

    /** Minutes to wait after the $attempt-th failed attempt (1-based): the last step repeats. */
    public static function delayMinutes(int $attempt): int
    {
        $steps = array_values(array_filter(array_map('intval', (array) config('cms.odoo.retry_minutes', [1, 5, 15, 60, 240])), fn (int $minutes) => $minutes > 0));
        if ($steps === []) {
            return 1;
        }

        return $steps[min(max(1, $attempt), count($steps)) - 1];
    }

    private function queue(string $kind, int $localId, string $reference): OdooOutboxEntry
    {
        $existing = OdooOutboxEntry::query()->where('kind', $kind)->where('local_id', $localId)->first();
        if ($existing !== null) {
            return $existing;
        }

        try {
            return OdooOutboxEntry::create(['kind' => $kind, 'local_id' => $localId, 'reference' => mb_substr($reference, 0, 64)]);
        } catch (QueryException) {
            // Two events for the same record at once (OrderPlaced and OrderPaid): the unique index kept one row.
            return OdooOutboxEntry::query()->where('kind', $kind)->where('local_id', $localId)->firstOrFail();
        }
    }

    private function leadForm(string $form): bool
    {
        $forms = trim((string) ($this->settings()['lead_forms'] ?? 'all'));

        return $forms === 'all' || in_array($form, array_map('trim', explode(',', $forms)), true);
    }

    /** @return list<string> */
    private function enabledKinds(): array
    {
        return array_keys(array_filter([
            OdooOutboxEntry::KIND_ORDER => $this->featureEnabled(OdooFeature::Orders),
            OdooOutboxEntry::KIND_LEAD => $this->featureEnabled(OdooFeature::Leads),
        ]));
    }

    private function claim(OdooOutboxEntry $entry): bool
    {
        $claimed = OdooOutboxEntry::query()->whereKey($entry->getKey())->where('status', OdooOutboxEntry::STATUS_PENDING)->update([
            'status' => OdooOutboxEntry::STATUS_SENDING,
            'last_attempt_at' => now(),
            'attempts' => $entry->attempts + 1,
            'updated_at' => now(),
        ]) === 1;
        if ($claimed) {
            $entry->refresh();
        }

        return $claimed;
    }

    private function releaseStale(): void
    {
        OdooOutboxEntry::query()->where('status', OdooOutboxEntry::STATUS_SENDING)
            ->where('last_attempt_at', '<', now()->subMinutes(self::STALE_SENDING_MINUTES))
            ->update(['status' => OdooOutboxEntry::STATUS_PENDING, 'next_attempt_at' => null, 'updated_at' => now()]);
    }

    /** @return 'retrying'|'failed' */
    private function fail(OdooOutboxEntry $entry, string $reason, string $detail, bool $retryable): string
    {
        $retry = $retryable && $entry->attempts < max(1, (int) config('cms.odoo.max_attempts', 8));
        $entry->forceFill([
            'status' => $retry ? OdooOutboxEntry::STATUS_PENDING : OdooOutboxEntry::STATUS_FAILED,
            'next_attempt_at' => $retry ? now()->addMinutes(self::delayMinutes($entry->attempts)) : null,
            'error_reason' => mb_substr($reason, 0, 32),
            'error_detail' => $this->sanitize($detail),
        ])->save();

        return $retry ? 'retrying' : 'failed';
    }

    /** Cut, and with the API key replaced should Odoo ever echo it. */
    private function sanitize(string $detail): ?string
    {
        $detail = trim($detail);
        $key = $this->registry->record(OdooConnector::KEY)?->secret(OdooConnector::SECRET_API_KEY);
        if ($key !== null) {
            $detail = str_replace($key, '[hidden]', $detail);
        }

        return $detail === '' ? null : mb_substr($detail, 0, self::DETAIL_LIMIT);
    }

    private function client(): OdooClient
    {
        if (! app()->bound(OdooClient::class)) {
            throw new OdooException(OdooErrorReason::NotConfigured);
        }

        return app(OdooClient::class);
    }

    private function order(OdooOutboxEntry $entry): Order
    {
        $order = Order::query()->with(['items', 'shippingAddress', 'paymentMethod'])->find($entry->local_id);

        return $order ?? throw new OdooOutboxError(self::ERROR_MISSING_RECORD);
    }

    private function submission(OdooOutboxEntry $entry): ContactSubmission
    {
        $submission = ContactSubmission::query()->with('page')->find($entry->local_id);

        return $submission ?? throw new OdooOutboxError(self::ERROR_MISSING_RECORD);
    }
}
