<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table): void {
            // Where a Knockout Game sits in its Round's bracket, counted from
            // 0: the winners of slots 2j and 2j + 1 meet in slot j of the
            // next Round. A Bye holds a slot too, so it cannot be read off
            // table numbers. Null in every other format.
            $table->unsignedSmallInteger('bracket_slot')->nullable()->after('table_number');
        });
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table): void {
            $table->dropColumn('bracket_slot');
        });
    }
};
