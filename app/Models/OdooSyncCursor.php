<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Progress and last result of one stream of the Odoo connector (diseno-odoo.md §4.1). Catalog streams keep an
 * incremental cursor `(cursor_write_date, cursor_id)`: Odoo's `write_date` as the UTC string it sends, never converted
 * to the site timezone, and the id that breaks ties. `requested_at` is a pending "Sync now"; `full_requested_at` a
 * pending "Sync everything" (reconciliation). The `connection` row stores in `state_json` the
 * App\Connectors\Odoo\OdooCapabilities found by "Test connection". Errors are stored sanitized (no API key, no URL).
 *
 * @property string $stream
 * @property string|null $cursor_write_date
 * @property int|null $cursor_id
 * @property array<string, int>|null $last_counts
 * @property list<array<string, mixed>>|null $last_errors
 * @property array<string, mixed>|null $state_json
 */
class OdooSyncCursor extends Model
{
    public const STREAM_CONNECTION = 'connection';

    public const STREAM_TEMPLATES = 'templates';

    public const STREAM_VARIANTS = 'variants';

    public const STREAM_STOCK = 'stock';

    public const STREAM_RECONCILE = 'reconcile';

    /**
     * Not a stream: the last «Volver a emparejar» (OdooConnectionOperations::rematch()), kept as the connector's
     * activity: `last_finished_at`, what was forgotten in `last_counts`, and `state_json` = {reason, by, user_id}.
     */
    public const STREAM_REMATCH = 'rematch';

    public const STATUS_RUNNING = 'running';

    public const STATUS_OK = 'ok';

    /** Cut by the time limit of the run: the next run resumes from the cursor. */
    public const STATUS_PARTIAL = 'partial';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'stream',
        'cursor_write_date',
        'cursor_id',
        'requested_at',
        'full_requested_at',
        'last_started_at',
        'last_finished_at',
        'last_success_at',
        'last_status',
        'consecutive_failures',
        'last_counts',
        'last_errors',
        'state_json',
    ];

    protected function casts(): array
    {
        return [
            'cursor_id' => 'integer',
            'requested_at' => 'datetime',
            'full_requested_at' => 'datetime',
            'last_started_at' => 'datetime',
            'last_finished_at' => 'datetime',
            'last_success_at' => 'datetime',
            'consecutive_failures' => 'integer',
            'last_counts' => 'array',
            'last_errors' => 'array',
            'state_json' => 'array',
        ];
    }
}
