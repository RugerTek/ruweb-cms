<?php

namespace App\Connectors\Odoo;

use App\Models\Locale;
use App\Models\OdooSyncCursor;

/**
 * The Odoo language the catalog is read in. Odoo answers translatable fields (product name, sales description,
 * attribute and value names) in the `lang` of the call's context and, without one, in its source language (en_US),
 * whatever the language of the API user: a store in Spanish imports «Restaurant Expenses» instead of «Gastos de
 * restaurante». Verified on Odoo 18 (XML-RPC, kwargs `context`) and 19 (JSON-2, `context` in the body), 2026-12-01.
 *
 * Odoo rejects a language that is not active («Invalid language code: es_419», a ValidationError) and fails the whole
 * call, so the code is picked among the active ones that «Probar conexión» read from `res.lang` (stored as
 * `languages` in the `connection` row): the site's base language (Locale::baseCode()) → its Odoo code, preferring the
 * regional variants of PREFERRED (es → es_PY, es_419, es_ES), then `xx_XX`, then any `xx_*`. en_US is always valid in
 * Odoo, active or not. No match: no `lang`, the names come in Odoo's source language and the panel warns.
 */
final class OdooLanguage
{
    /** Odoo codes tried first for a site language, in order. */
    public const PREFERRED = [
        'es' => ['es_PY', 'es_419', 'es_ES'],
        'en' => ['en_US', 'en_GB'],
        'pt' => ['pt_BR', 'pt_PT'],
    ];

    /** Odoo's source language: always accepted in a context, even when it is not active. */
    public const SOURCE = 'en_US';

    /**
     * The Odoo code for $siteLocale among $active (Odoo codes of the active `res.lang`); null when Odoo has none.
     *
     * @param  list<string>  $active
     */
    public static function pick(string $siteLocale, array $active): ?string
    {
        $locale = str_replace('-', '_', trim($siteLocale));
        $language = strtolower(explode('_', $locale)[0]);
        if ($language === '') {
            return null;
        }
        $active = array_values(array_filter($active, fn ($code) => is_string($code) && $code !== ''));
        $wanted = array_unique([
            $locale,
            ...self::PREFERRED[$language] ?? [],
            $language.'_'.strtoupper($language),
            $language,
        ]);
        foreach ($wanted as $code) {
            if (in_array($code, $active, true)) {
                return $code;
            }
        }
        $others = array_values(array_filter($active, fn (string $code) => str_starts_with($code, $language.'_') || str_starts_with($code, $language.'@')));
        sort($others);
        if ($others !== []) {
            return $others[0];
        }

        return $language === 'en' ? self::SOURCE : null;
    }

    /**
     * The code for the site's base language among the languages the last «Probar conexión» found; null while never
     * tested (or tested by a version that did not read them) or when Odoo has no such language active.
     */
    public static function forSite(): ?string
    {
        $state = OdooSyncCursor::query()->where('stream', OdooSyncCursor::STREAM_CONNECTION)->value('state_json');
        $state = is_string($state) ? json_decode($state, true) : $state;
        $languages = is_array($state) && is_array($state['languages'] ?? null) ? array_values(array_filter($state['languages'], 'is_string')) : [];

        return $languages === [] ? null : self::pick(Locale::baseCode(), $languages);
    }

    /**
     * `['lang' => code]` to merge into a read's context, or [] without a language.
     *
     * @return array<string, string>
     */
    public static function context(?string $code): array
    {
        return $code === null || $code === '' ? [] : ['lang' => $code];
    }
}
