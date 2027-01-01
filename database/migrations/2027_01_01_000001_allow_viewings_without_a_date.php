<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A viewing nobody remembers the date of is kept without one, and so is a
 * drop of it that was taken back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plays', function (Blueprint $table) {
            $table->timestamp('watched_at')->nullable()->change();
        });

        Schema::table('undone_drops', function (Blueprint $table) {
            $table->timestamp('dropped_at')->nullable()->change();
        });
    }

    /**
     * Refused while any entry has no date: a date would have to be made up
     * for it, and a migration does not decide that.
     */
    public function down(): void
    {
        if (DB::table('plays')->whereNull('watched_at')->exists() || DB::table('undone_drops')->whereNull('dropped_at')->exists()) {
            throw new RuntimeException('Some history entries have no date; give them one or delete them before rolling back.');
        }

        Schema::table('undone_drops', function (Blueprint $table) {
            $table->timestamp('dropped_at')->nullable(false)->change();
        });

        Schema::table('plays', function (Blueprint $table) {
            $table->timestamp('watched_at')->nullable(false)->change();
        });
    }
};
