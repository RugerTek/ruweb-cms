<?php

namespace App\Services\Odoo\Outbox;

/** What a sender created (or found) in Odoo: stored on the outbox row and shown on the order. */
final class OdooSendResult
{
    public function __construct(
        public readonly string $model,
        public readonly int $id,
        public readonly ?string $name = null,
        public readonly ?string $warning = null,
    ) {}
}
