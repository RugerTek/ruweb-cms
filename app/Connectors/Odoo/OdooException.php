<?php

namespace App\Connectors\Odoo;

use RuntimeException;

/**
 * Every failure of an App\Contracts\Connectors\OdooClient call. The exception message is the reason code only; $detail is
 * what Odoo said (its `faultString` or JSON-2 `message`), cut to DETAIL_LIMIT characters, for the sync and outbox logs.
 * Neither ever carries the API key or the URL (Guzzle's connection messages include the URL: they are not propagated).
 */
final class OdooException extends RuntimeException
{
    public const DETAIL_LIMIT = 500;

    public readonly string $detail;

    public function __construct(public readonly OdooErrorReason $reason, string $detail = '')
    {
        $this->detail = mb_substr(trim($detail), 0, self::DETAIL_LIMIT);
        parent::__construct('Odoo: '.$reason->value);
    }
}
