<?php

namespace App\Console\Commands;

use App\Contracts\Connectors\OdooClient;
use App\Services\Odoo\Catalog\OdooCatalogSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Catalog Odoo → site (App\Services\Odoo\Catalog\OdooCatalogSync, plans: diseno-odoo.md §4.1). Scheduled every minute
 * (cron of cPanel); it decides by itself whether a run is due: `sync_every_minutes` since the last one, a pending
 * «Sincronizar ahora» / «Sincronizar todo», or an unfinished run. One run at a time (cache lock), each within
 * `cms.odoo.run_seconds`. Does nothing while the connector, its catalog function or the shop catalog is off.
 *
 * --now runs even if it is not due; --full first asks for «Sincronizar todo» (everything read again + reconciliation).
 * Prints counts and sanitized error texts only: never credentials nor Odoo responses.
 */
class OdooSyncCatalogCommand extends Command
{
    protected $signature = 'odoo:sync-catalog {--now : Run even if the interval has not passed} {--full : Read every product again and reconcile}';

    protected $description = 'Bring products, variants, prices, stock and images from Odoo (scheduled every minute; runs when due).';

    public function handle(): int
    {
        // The client is bound by ConnectorServiceProvider; without it there is no Odoo to read.
        $sync = app()->bound(OdooClient::class) ? app(OdooCatalogSync::class) : null;
        if ($sync === null || ! $sync->enabled()) {
            $this->line('Odoo catalog: off (connector, catalog function or shop catalog disabled).');

            return self::SUCCESS;
        }
        if ($this->option('full')) {
            $sync->requestFull();
        }
        if (! $this->option('now') && ! $this->option('full') && ! $sync->due()) {
            $this->line('Odoo catalog: not due yet.');

            return self::SUCCESS;
        }

        $lock = Cache::lock(OdooCatalogSync::LOCK, max(60, (int) config('cms.odoo.run_seconds', 40) * 3));
        if (! $lock->get()) {
            $this->line('Odoo catalog: another run is in progress.');

            return self::SUCCESS;
        }
        try {
            $result = $sync->run();
        } finally {
            $lock->release();
        }

        $counts = collect($result['counts'])->filter()->map(fn (int $count, string $key) => "{$key}={$count}")->implode(', ');
        $this->line("Odoo catalog: {$result['status']}".($counts !== '' ? " ({$counts})" : ''));
        foreach ($result['errors'] as $error) {
            $this->warn('- '.OdooCatalogSync::errorMessage($error));
        }

        return $result['status'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
