<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sensitive actions a support request did (user created, administrator role, custom code, email settings, reset
 * link), in words for the client notice: names and emails, never a secret (SupportSensitiveActions).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_audit', function (Blueprint $table) {
            $table->json('actions')->nullable()->after('changed_fields');
        });
    }

    public function down(): void
    {
        Schema::table('support_audit', function (Blueprint $table) {
            $table->dropColumn('actions');
        });
    }
};
