<?php

namespace App\Services\SupportAccess;

use App\Mail\SupportActionAlert;
use App\Models\SupportAudit;
use App\Models\SupportSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * What RügerTek support did that touches access to the site (docs/operations/support-access.md#sensitive-actions):
 * a user created, the administrator role or custom code granted, the email settings changed, a password reset link
 * sent. Each one is kept on the support request's record (`support_audit.actions`), read in plain words in the
 * client's home notice, and mailed to RügerTek (`RUWEB_SUPPORT_ALERT_EMAIL`). The client is not asked to do anything:
 * the check is RügerTek's. Only names, emails and setting names are kept or sent, never a secret.
 */
class SupportSensitiveActions
{
    /** Request attribute the recorder stores in `support_audit.actions`. */
    public const ATTRIBUTE = 'support_sensitive_actions';

    public const USER_CREATED = 'user_created';

    public const ADMIN_GRANTED = 'admin_granted';

    public const CUSTOM_CODE_GRANTED = 'custom_code_granted';

    public const MAIL_CHANGED = 'mail_changed';

    public const RESET_LINK_SENT = 'reset_link_sent';

    /** Lines the home notice shows before «and N more». */
    public const NOTICE_LINES = 5;

    /**
     * Records the action on the current support request and mails RügerTek. Outside a support session it does nothing.
     * Called before the change when it touches the email settings, so the alert leaves with the old settings.
     *
     * @param  array<string, mixed>  $details  `name` and `email` of the user it affected; `fields` for the email settings
     */
    public function report(string $action, array $details = []): void
    {
        // The request the middleware holds: a FormRequest in the controller is a copy.
        $request = request();
        $support = $request->attributes->get('support_session');
        if (! $support instanceof SupportSession) {
            return;
        }
        $entry = ['action' => $action] + array_intersect_key($details, array_flip(['name', 'email', 'admin', 'fields']));
        $request->attributes->set(self::ATTRIBUTE, [...(array) $request->attributes->get(self::ATTRIBUTE, []), $entry]);
        $this->alert($support, $entry);
    }

    /** One action in plain words, in the current locale: «Creó el usuario Laura (laura@cliente.com.py)». */
    public function describe(array $entry): string
    {
        $who = ['name' => (string) ($entry['name'] ?? ''), 'email' => (string) ($entry['email'] ?? '')];

        return match ($entry['action'] ?? null) {
            self::USER_CREATED => __(($entry['admin'] ?? false) ? 'support.sensitive.user_created_admin' : 'support.sensitive.user_created', $who),
            self::ADMIN_GRANTED => __('support.sensitive.admin_granted', $who),
            self::CUSTOM_CODE_GRANTED => __('support.sensitive.custom_code_granted', $who),
            self::MAIL_CHANGED => __('support.sensitive.mail_changed', ['fields' => collect((array) ($entry['fields'] ?? []))
                ->map(fn ($field) => __('support.sensitive.mail_fields.'.$field))->implode(', ')]),
            self::RESET_LINK_SENT => __('support.sensitive.reset_link_sent', $who),
            default => '',
        };
    }

    /**
     * The sensitive actions of these support sessions that went through, oldest first, in plain words.
     *
     * @param  Collection<int, SupportSession>  $sessions
     * @return list<string>
     */
    public function linesFor(Collection $sessions): array
    {
        if ($sessions->isEmpty()) {
            return [];
        }

        return SupportAudit::query()->whereIn('session_id', $sessions->pluck('id'))->whereNotNull('actions')
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '<', 400))
            ->orderBy('at')->orderBy('id')->get()
            ->flatMap(fn (SupportAudit $row) => collect((array) $row->actions)->map(fn ($entry) => is_array($entry) ? $this->describe($entry) : ''))
            ->filter()->values()->all();
    }

    private function alert(SupportSession $support, array $entry): void
    {
        $to = trim((string) config('cms.support_access.alert_email'));
        if ($to === '') {
            return;
        }
        try {
            Mail::to($to)->send(new SupportActionAlert($support, $entry));
        } catch (Throwable $e) {
            // Never blocks the action: the record stays in Actividad de soporte and in the client notice.
            Log::warning('Support action alert failed ('.($entry['action'] ?? '?').'): '.$e->getMessage());
        }
    }
}
