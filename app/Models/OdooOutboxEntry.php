<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Something the site must create in Odoo (diseno-odoo.md §4.2–4.3): an order (`sale.order`) or a contact form
 * submission (`crm.lead`). One row per (kind, local_id), so queueing twice is harmless; `reference` is what Odoo is
 * searched by before creating again (the order number in `client_order_ref`). Sent by the scheduler, never during a
 * visitor's request: while Odoo is down the row waits for `next_attempt_at`. `error_detail` is sanitized; `warning`
 * notes a sent record that needs a look (`total_mismatch`).
 *
 * @property string $kind
 * @property int $local_id
 * @property string $reference
 * @property string $status
 * @property int $attempts
 */
class OdooOutboxEntry extends Model
{
    public const KIND_ORDER = 'order';

    public const KIND_LEAD = 'lead';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    protected $table = 'odoo_outbox';

    protected $fillable = [
        'kind',
        'local_id',
        'reference',
        'status',
        'attempts',
        'next_attempt_at',
        'last_attempt_at',
        'error_reason',
        'error_detail',
        'warning',
        'odoo_model',
        'odoo_id',
        'odoo_name',
        'sent_at',
    ];

    protected $attributes = ['status' => self::STATUS_PENDING, 'attempts' => 0];

    protected function casts(): array
    {
        return [
            'local_id' => 'integer',
            'attempts' => 'integer',
            'odoo_id' => 'integer',
            'next_attempt_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    /** Pending rows whose next attempt is due. */
    public function scopeDue(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING)
            ->where(fn (Builder $query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()));
    }
}
