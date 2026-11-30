<?php

namespace App\Console\Commands;

use App\Services\Odoo\Outbox\OdooOutbox;
use Illuminate\Console\Command;

/**
 * Sends the Odoo outbox (plans: diseno-odoo.md §4.2–4.3): web orders as `sale.order` and contact form submissions as
 * `crm.lead`, OdooOutbox::run() — at most `cms.odoo.outbox_batch_size` rows and `cms.odoo.run_seconds` seconds per run,
 * rows whose retry time has not come are left for later. Meant for the scheduler every minute without overlapping
 * (cron every minute on cPanel). Does nothing while the connector or both features are off.
 * `--retry-failed` first puts the failed rows back in the queue (the panel's "Retry errors").
 */
class OdooSendOutboxCommand extends Command
{
    protected $signature = 'odoo:send-outbox {--retry-failed : Put failed orders and leads back in the queue first}';

    protected $description = 'Send pending web orders and contact form leads to Odoo, retrying the ones that failed for a while.';

    public function handle(OdooOutbox $outbox): int
    {
        if ($this->option('retry-failed')) {
            $this->line(sprintf('Back in the queue: %d.', $outbox->retryFailed()));
        }

        $counts = $outbox->run();
        $this->line(sprintf('Odoo outbox: %d sent, %d to retry later, %d failed.', $counts['sent'], $counts['retrying'], $counts['failed']));

        return self::SUCCESS;
    }
}
