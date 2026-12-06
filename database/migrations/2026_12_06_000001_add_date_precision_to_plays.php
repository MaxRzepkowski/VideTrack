<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How much of a viewing's moment its date tells: the moment itself, or only
 * the day a history dated it by. Every entry already held reads as a moment
 * here; the data migration after it marks those it can tell were dated by
 * day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plays', function (Blueprint $table) {
            $table->string('date_precision')->default('exact');
        });
    }

    public function down(): void
    {
        Schema::table('plays', function (Blueprint $table) {
            $table->dropColumn('date_precision');
        });
    }
};
