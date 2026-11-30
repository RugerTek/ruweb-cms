<?php

namespace App\Events\Forms;

use App\Models\Page;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A public form stored a submission that passed validation, reCAPTCHA and the honeypot (honeypot hits never get
 * here), dispatched by the form's controller after the administrators were notified. $form is its `cms.forms` key
 * (`contact`). Listeners run inside the visitor's request: they only record work for later (the Odoo outbox,
 * App\Listeners\Odoo\QueueLeadForOdoo) and must never throw or call an external service.
 */
final class SubmissionReceived
{
    use Dispatchable;

    public function __construct(
        public readonly string $form,
        public readonly Model $submission,
        public readonly ?Page $page = null,
    ) {}
}
