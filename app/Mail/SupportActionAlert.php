<?php

namespace App\Mail;

use App\Models\SupportSession;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Internal notice to RügerTek (`RUWEB_SUPPORT_ALERT_EMAIL`) of a sensitive action done in support mode
 * (docs/operations/support-access.md#sensitive-actions): site, operator, action, who it affected, when and the
 * session's reason. Always in Spanish, for RügerTek. Names, emails and setting names only, never a secret.
 */
class SupportActionAlert extends Mailable
{
    use Queueable, SerializesModels;

    public Carbon $at;

    /** @param  array<string, mixed>  $entry  as SupportSensitiveActions::report() keeps it */
    public function __construct(public SupportSession $support, public array $entry)
    {
        $this->at = Carbon::now(config('app.timezone'));
        $this->locale('es');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('support.alert.subject', ['site' => config('app.name'), 'operator' => $this->support->operator_email]),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.support-action-alert');
    }
}
