<?php

namespace App\Connectors\Odoo;

/** The Odoo user the API key belongs to, as "Test connection" shows it. */
final class OdooIdentity
{
    public function __construct(
        public readonly int $uid,
        public readonly string $name,
        public readonly string $login,
    ) {}
}
