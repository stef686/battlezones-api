<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the Invite last went out, kept apart from updated_at: revoking an
     * Invite, as claiming an account does, writes the row without sending it.
     */
    public function up(): void
    {
        Schema::table('event_invites', function (Blueprint $table): void {
            $table->timestamp('sent_at')->nullable()->after('revoked_at');
        });

        // The best record there is of an earlier send.
        DB::table('event_invites')->update(['sent_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('event_invites', function (Blueprint $table): void {
            $table->dropColumn('sent_at');
        });
    }
};
