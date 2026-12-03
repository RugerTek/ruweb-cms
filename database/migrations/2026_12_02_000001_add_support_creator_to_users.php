<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A user created during a RügerTek support session keeps who created it (docs/operations/support-access.md#users):
 * the operator's email, shown to the client in user management, and the support session id, which leads to its
 * activity. No foreign key on purpose: support tables never travel in snapshots, so a restored site may not have that
 * session, and the email alone still tells the client who it was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('created_by_support_operator')->nullable();
            $table->unsignedBigInteger('created_by_support_session_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['created_by_support_operator', 'created_by_support_session_id']);
        });
    }
};
