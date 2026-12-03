<?php

namespace App\Services\SupportAccess;

use App\Mail\SupportActionAlert;
use App\Models\SupportAudit;
use App\Models\SupportSession;
use App\Services\Mail\MailSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * What RügerTek support did that touches access to the site (docs/operations/support-access.md#sensitive-actions):
 * a user created, the administrator role or custom code granted, the email settings changed, a password reset link
 * sent. Each one is kept on the support request's record (`support_audit.actions`), read in plain words in the
 * client's home notice and in Actividad de soporte, and mailed to RügerTek (`RUWEB_SUPPORT_ALERT_EMAIL`) by the
 * server's own mail (MailSettings::alertMailer()), never by the one support can set in Admin > Email. The client is not
 * asked to do anything: the check is RügerTek's. Only names, emails and setting names are kept or sent, never a secret.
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

    /** `alert` of an entry: the mail to RügerTek went out, failed, or the server has no mail of its own. */
    public const ALERT_SENT = 'sent';

    public const ALERT_FAILED = 'failed';

    public const ALERT_NO_SERVER_MAIL = 'no_server_mail';

    /** Keys an entry keeps: names, emails, setting names and the alert's outcome, never a value. */
    public const ENTRY_KEYS = ['action', 'name', 'email', 'admin', 'fields', 'alert'];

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
        $alert = $this->alert($support, $entry);
        if ($alert !== null) {
            $entry['alert'] = $alert;
        }
        $request->attributes->set(self::ATTRIBUTE, [...(array) $request->attributes->get(self::ATTRIBUTE, []), $entry]);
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

    /** Why the mail to RügerTek did not go out, in plain words, or null when it did (or none was due). */
    public function describeAlert(array $entry): ?string
    {
        return match ($entry['alert'] ?? null) {
            self::ALERT_FAILED => __('support.sensitive.alert_failed'),
            self::ALERT_NO_SERVER_MAIL => __('support.sensitive.alert_no_server_mail'),
            default => null,
        };
    }

    /**
     * The sensitive actions of one record row for Actividad de soporte: each in plain words, followed by a line when its
     * mail to RügerTek did not go out.
     *
     * @return list<string>
     */
    public function linesForAudit(SupportAudit $audit): array
    {
        return collect((array) $audit->actions)->filter(fn ($entry) => is_array($entry))
            ->flatMap(fn (array $entry) => [$this->describe($entry), $this->describeAlert($entry)])
            ->filter()->values()->all();
    }

    /**
     * One record row's actions for MCP (support_activity_list): the kept keys plus `text`, in plain words.
     *
     * @return list<array<string, mixed>>
     */
    public function entriesFor(SupportAudit $audit): array
    {
        return collect((array) $audit->actions)->filter(fn ($entry) => is_array($entry))
            ->map(fn (array $entry) => array_intersect_key($entry, array_flip(self::ENTRY_KEYS)) + ['text' => $this->describe($entry)])
            ->values()->all();
    }

    /**
     * The sensitive actions of these support sessions that went through, oldest first, in plain words. With $after,
     * only the ones done after it (the moment the client closed the notice, SupportNotices::since()).
     *
     * @param  Collection<int, SupportSession>  $sessions
     * @return list<string>
     */
    public function linesFor(Collection $sessions, ?CarbonInterface $after = null): array
    {
        if ($sessions->isEmpty()) {
            return [];
        }

        return self::applied(SupportAudit::query()->whereIn('session_id', $sessions->pluck('id')))
            ->when($after !== null, fn ($query) => $query->where('at', '>', $after))
            ->orderBy('at')->orderBy('id')->get()
            ->flatMap(fn (SupportAudit $row) => collect((array) $row->actions)->map(fn ($entry) => is_array($entry) ? $this->describe($entry) : ''))
            ->filter()->values()->all();
    }

    /**
     * Record rows that carry sensitive actions and went through (a form the site rejected changed nothing).
     *
     * @param  Builder<SupportAudit>|HasMany<SupportAudit, SupportSession>  $query
     * @return Builder<SupportAudit>|HasMany<SupportAudit, SupportSession>
     */
    public static function applied(Builder|HasMany $query): Builder|HasMany
    {
        return $query->whereNotNull('actions')->where(fn ($query) => $query->whereNull('status')->orWhere('status', '<', 400));
    }

    /**
     * Mails RügerTek by the server's own mail. Null when no address is set (nothing is due), else the outcome. Never
     * blocks the action: a failure is logged as an error and kept on the entry, so it shows in Actividad de soporte.
     */
    private function alert(SupportSession $support, array $entry): ?string
    {
        $to = trim((string) config('cms.support_access.alert_email'));
        if ($to === '') {
            return null;
        }
        $mail = app(MailSettings::class);
        $mailer = $mail->alertMailer();
        if ($mailer === null) {
            Log::error('Support action alert not sent ('.($entry['action'] ?? '?').'): the server has no mail of its own. Set RUWEB_SUPPORT_ALERT_MAILER or MAIL_MAILER (with its MAIL_* values) in .env; Admin > Email is never used for these alerts.');

            return self::ALERT_NO_SERVER_MAIL;
        }
        try {
            $alert = new SupportActionAlert($support, $entry);
            if (($from = $mail->serverFromAddress()) !== null) {
                $alert->from($from, (string) config('app.name'));
            }
            Mail::mailer($mailer)->to($to)->send($alert);

            return self::ALERT_SENT;
        } catch (Throwable $e) {
            Log::error('Support action alert failed ('.($entry['action'] ?? '?').', mailer '.$mailer.'): '.$mail->scrub($e->getMessage()));

            return self::ALERT_FAILED;
        }
    }
}
