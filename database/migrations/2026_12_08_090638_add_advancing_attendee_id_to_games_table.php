<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table): void {
            // Who an Organiser named to go through from a Knockout Game level
            // on every ranked Score Type. Apart from the Result, which still
            // stands as a draw; null on every Game the ranking order decides.
            $table->foreignId('advancing_attendee_id')
                ->nullable()
                ->after('is_bye')
                ->constrained('event_attendees')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('advancing_attendee_id');
        });
    }
};
