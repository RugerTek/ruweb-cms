<?php

namespace App\Services\Odoo\Outbox;

use App\Contracts\Connectors\OdooClient;
use App\Models\OdooLink;

/**
 * The Odoo contact (`res.partner`) of a customer email (plans: diseno-odoo.md §4.2 step 2, risk R7). Emails are
 * normalized (trimmed, lower case) and paired once in `odoo_links` (local_type `partner`, local_key = the email), so
 * later orders skip the search. An existing partner is never edited: it may be a company the seller keeps by hand.
 *
 * The search uses `=ilike` (equal, ignoring case) and then compares in PHP too, because `_` and `%` in an email are
 * wildcards for Odoo's `=ilike`: `ana_p@x.com` must not pick `anaxp@x.com`. The oldest match wins (`id asc`).
 */
final class OdooPartnerResolver
{
    public const MODEL = 'res.partner';

    /** Candidates read per search, enough to skip wildcard look-alikes. */
    private const SEARCH_LIMIT = 5;

    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** The partner already paired with or holding $email; null when Odoo has none (nothing is created). */
    public function find(OdooClient $client, string $email): ?int
    {
        $email = self::normalize($email);
        if ($email === '') {
            return null;
        }

        $link = OdooLink::query()->where('odoo_model', self::MODEL)->where('local_type', OdooLink::LOCAL_PARTNER)->where('local_key', $email)->first();
        if ($link !== null) {
            if ($client->read(self::MODEL, [$link->odoo_id], ['email']) !== []) {
                return $link->odoo_id;
            }
            // Deleted (or archived) in Odoo since: forget the pair and look again.
            $link->delete();
        }

        $matches = $client->searchRead(self::MODEL, [['email', '=ilike', $email]], ['email'], self::SEARCH_LIMIT, 0, 'id asc');
        foreach ($matches as $partner) {
            if (is_string($partner['email'] ?? null) && self::normalize($partner['email']) === $email) {
                $this->pair((int) $partner['id'], $email);

                return (int) $partner['id'];
            }
        }

        return null;
    }

    /**
     * The partner of $email, created as a customer (in Paraguay, with the delivery address when there is one) if
     * Odoo has none.
     *
     * @param  array{street?: string|null, city?: string|null}  $address
     */
    public function resolve(OdooClient $client, string $name, string $email, ?string $phone = null, array $address = []): int
    {
        $existing = $this->find($client, $email);
        if ($existing !== null) {
            return $existing;
        }

        $values = array_filter([
            'name' => trim($name) !== '' ? trim($name) : self::normalize($email),
            'email' => self::normalize($email),
            'phone' => filled($phone) ? trim((string) $phone) : null,
            'street' => filled($address['street'] ?? null) ? trim((string) $address['street']) : null,
            'city' => filled($address['city'] ?? null) ? trim((string) $address['city']) : null,
            'customer_rank' => 1,
            'country_id' => $this->countryId($client),
        ], fn ($value) => $value !== null);

        $id = $client->create(self::MODEL, $values);
        $this->pair($id, self::normalize($email));

        return $id;
    }

    private function pair(int $partnerId, string $email): void
    {
        if ($email === '') {
            return;
        }
        OdooLink::query()->where('odoo_model', self::MODEL)->where(fn ($query) => $query
            ->where('odoo_id', $partnerId)
            ->orWhere(fn ($query) => $query->where('local_type', OdooLink::LOCAL_PARTNER)->where('local_key', $email)))
            ->delete();
        OdooLink::create(['odoo_model' => self::MODEL, 'odoo_id' => $partnerId, 'local_type' => OdooLink::LOCAL_PARTNER, 'local_key' => $email]);
    }

    /** Odoo's id of the customers' country (`cms.odoo.country`, ISO code, PY); null if Odoo does not know it. */
    private function countryId(OdooClient $client): ?int
    {
        $code = strtoupper((string) config('cms.odoo.country', 'PY'));
        $country = $client->searchRead('res.country', [['code', '=', $code]], ['code'], 1);

        return isset($country[0]['id']) ? (int) $country[0]['id'] : null;
    }
}
