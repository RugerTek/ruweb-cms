<?php

namespace App\Services\Odoo\Outbox;

use App\Connectors\Odoo\OdooException;
use App\Contracts\Connectors\OdooClient;
use App\Models\ContactSubmission;
use App\Support\SiteUrl;
use Illuminate\Support\Str;

/**
 * Creates one contact form submission in Odoo's CRM as a `crm.lead` (plans: diseno-odoo.md §2.3 and §4.3). Run by
 * OdooOutbox from the scheduler: the visitor's form never waits for Odoo.
 *
 * - Idempotency: `crm.lead` has no field for an outside reference, so the description carries MARKER (`[Ruweb #12]`)
 *   and a lead with that mark and the same email is paired instead of created again (archived ones too).
 * - `type` is not sent: Odoo picks a lead or an opportunity by itself, depending on whether the seller uses leads.
 * - The partner is set when the email already belongs to one; the lead never creates a partner.
 * - Source (`utm.source`): the panel's "Source", by default "Website <host>", found by name or created. Medium:
 *   Odoo's "Website" (`utm.medium`). Both are optional: if the UTM models answer with an error they are left out
 *   rather than losing the lead.
 * - `team_id`: the panel's sales team for leads, when chosen.
 * - `user_id` (salesperson) goes as `false` on purpose: without it Odoo makes the creator (the integration user)
 *   the salesperson. Verified on Odoo 19: the lead stays without salesperson and keeps the chosen team; the team
 *   assigns it only if the seller turned on Odoo's own lead assignment.
 */
final class OdooLeadSender
{
    public const MODEL = 'crm.lead';

    /** Name of Odoo's own "Website" medium (`utm.utm_medium_website`). */
    public const MEDIUM = 'Website';

    /** Words of the message used as the lead's name when the visitor wrote no subject. */
    private const NAME_WORDS = 8;

    public function __construct(private readonly OdooPartnerResolver $partners) {}

    public static function marker(int $submissionId): string
    {
        return '[Ruweb #'.$submissionId.']';
    }

    /** @param array<string, mixed> $settings the connector settings */
    public function send(ContactSubmission $submission, OdooClient $client, array $settings): OdooSendResult
    {
        $email = OdooPartnerResolver::normalize((string) $submission->email);
        $marker = self::marker((int) $submission->id);

        $domain = [['description', 'like', $marker]];
        if ($email !== '') {
            $domain[] = ['email_from', '=ilike', $email];
        }
        $existing = $client->searchRead(self::MODEL, $domain, ['name'], 1, 0, 'id asc', ['active_test' => false]);
        if ($existing !== []) {
            return new OdooSendResult(self::MODEL, (int) $existing[0]['id'], is_string($existing[0]['name'] ?? null) ? $existing[0]['name'] : null);
        }

        $name = $this->name($submission);
        $values = array_filter([
            'name' => $name,
            'contact_name' => (string) $submission->name,
            'email_from' => $email !== '' ? $email : null,
            'phone' => filled($submission->phone) ? (string) $submission->phone : null,
            'description' => $this->description($submission, $marker),
            'partner_id' => $this->partners->find($client, $email),
            'source_id' => $this->sourceId($client, $settings),
            'medium_id' => $this->mediumId($client),
            'team_id' => (int) ($settings['leads_team_id'] ?? 0) > 0 ? (int) $settings['leads_team_id'] : null,
        ], fn ($value) => $value !== null && $value !== '');
        $values['user_id'] = false;

        $id = $client->create(self::MODEL, $values);

        return new OdooSendResult(self::MODEL, $id, $name);
    }

    private function name(ContactSubmission $submission): string
    {
        $topic = filled($submission->subject)
            ? trim((string) $submission->subject)
            : Str::words(trim(preg_replace('/\s+/u', ' ', (string) $submission->message) ?? ''), self::NAME_WORDS, '…');

        return Str::limit(__('odoo_outbox.lead_name', ['topic' => $topic]), 250, '…');
    }

    /** HTML (an Html field in Odoo): the message, where it was sent from and the idempotency mark, escaped. */
    private function description(ContactSubmission $submission, string $marker): string
    {
        $paragraphs = [(string) $submission->message];
        if (filled($submission->phone)) {
            $paragraphs[] = __('odoo_outbox.lead_phone', ['phone' => $submission->phone]);
        }
        $page = $submission->page?->url();
        if (filled($page)) {
            $paragraphs[] = __('odoo_outbox.lead_page', ['page' => $page]);
        }
        $paragraphs[] = __('odoo_outbox.lead_received', ['date' => $submission->created_at?->format('d/m/Y H:i') ?? '']).' '.$marker;

        return implode('', array_map(fn (string $text) => '<p>'.nl2br(e($text), false).'</p>', $paragraphs));
    }

    /** @param array<string, mixed> $settings */
    private function sourceId(OdooClient $client, array $settings): ?int
    {
        $name = trim((string) ($settings['lead_source'] ?? ''));
        if ($name === '') {
            $name = __('odoo_outbox.lead_source_default', ['host' => (string) (parse_url(SiteUrl::origin(), PHP_URL_HOST) ?: SiteUrl::origin())]);
        }

        try {
            $found = $client->searchRead('utm.source', [['name', '=', $name]], ['name'], 1, 0, 'id asc');

            return $found !== [] ? (int) $found[0]['id'] : $client->create('utm.source', ['name' => $name]);
        } catch (OdooException $exception) {
            if ($exception->reason->retryable()) {
                throw $exception;
            }

            return null;
        }
    }

    private function mediumId(OdooClient $client): ?int
    {
        try {
            $found = $client->searchRead('utm.medium', [['name', '=ilike', self::MEDIUM]], ['name'], 1, 0, 'id asc');

            return $found !== [] ? (int) $found[0]['id'] : null;
        } catch (OdooException $exception) {
            if ($exception->reason->retryable()) {
                throw $exception;
            }

            return null;
        }
    }
}
