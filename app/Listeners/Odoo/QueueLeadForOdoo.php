<?php

namespace App\Listeners\Odoo;

use App\Events\Forms\SubmissionReceived;
use App\Services\Odoo\Outbox\OdooOutbox;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Puts contact form submissions in the Odoo outbox as CRM leads (plans: diseno-odoo.md §4.3), registered by Laravel's
 * listener discovery. Runs inside the visitor's request, so it only writes a row (when the Leads feature is on and
 * the form is one of `lead_forms`) and never throws: the visitor always gets the "message sent" answer.
 */
final class QueueLeadForOdoo
{
    public function __construct(private readonly OdooOutbox $outbox) {}

    public function handle(SubmissionReceived $event): void
    {
        try {
            $this->outbox->queueLead($event->form, $event->submission);
        } catch (Throwable $exception) {
            Log::error('Odoo outbox could not queue a form submission.', ['form' => $event->form, 'exception' => $exception::class]);
        }
    }
}
