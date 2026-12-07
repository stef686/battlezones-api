<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            // When the Lead called the Event off, and why if they said: what
            // everyone holding its link reads in the notice. Set together with
            // the Cancelled status and never cleared by an Organiser.
            $table->timestamp('cancelled_at')->nullable()->after('status');
            $table->string('cancellation_reason', 500)->nullable()->after('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn(['cancelled_at', 'cancellation_reason']);
        });
    }
};
