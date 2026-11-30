<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Odoo connector (App\Connectors\Odoo\OdooConnector, plans: diseno-odoo.md §5). Created on every site, like the shop
 * tables; turning the connector off never deletes them. Odoo ids are integers; `write_date` values are kept as the UTC
 * strings Odoo sends (`Y-m-d H:i:s`), so cursors compare exactly what Odoo compares.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Odoo record ↔ site record (App\Models\OdooLink).
        Schema::create('odoo_links', function (Blueprint $table) {
            $table->id();
            $table->string('odoo_model', 64);
            $table->unsignedBigInteger('odoo_id');
            $table->string('local_type', 32);
            $table->unsignedBigInteger('local_id')->nullable();
            // Normalized email for partners.
            $table->string('local_key', 190)->nullable();
            $table->string('odoo_write_date', 19)->nullable();
            $table->string('fingerprint', 64)->nullable();
            $table->string('image_hash', 64)->nullable();
            $table->timestamp('missing_at')->nullable();
            // A published product the connector turned into a draft: published again when its template comes back.
            $table->timestamp('drafted_at')->nullable();
            $table->timestamps();

            $table->unique(['odoo_model', 'odoo_id']);
            // A single-variant product is paired twice: with its product.template and its product.product.
            $table->unique(['odoo_model', 'local_type', 'local_id']);
            $table->unique(['odoo_model', 'local_type', 'local_key']);
        });

        // One row per stream: cursor, pending "sync now", last run (App\Models\OdooSyncCursor).
        Schema::create('odoo_sync_cursors', function (Blueprint $table) {
            $table->id();
            $table->string('stream', 32)->unique();
            $table->string('cursor_write_date', 19)->nullable();
            $table->unsignedBigInteger('cursor_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('full_requested_at')->nullable();
            $table->timestamp('last_started_at')->nullable();
            $table->timestamp('last_finished_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('last_status', 16)->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->json('last_counts')->nullable();
            $table->json('last_errors')->nullable();
            $table->json('state_json')->nullable();
            $table->timestamps();
        });

        // Orders and leads to create in Odoo, with retries (App\Models\OdooOutboxEntry).
        Schema::create('odoo_outbox', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16);
            $table->unsignedBigInteger('local_id');
            $table->string('reference', 64);
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('error_reason', 32)->nullable();
            $table->text('error_detail')->nullable();
            $table->string('warning', 64)->nullable();
            $table->string('odoo_model', 64)->nullable();
            $table->unsignedBigInteger('odoo_id')->nullable();
            $table->string('odoo_name', 64)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['kind', 'local_id']);
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odoo_outbox');
        Schema::dropIfExists('odoo_sync_cursors');
        Schema::dropIfExists('odoo_links');
    }
};
