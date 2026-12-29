<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plays', function (Blueprint $table) {
            // Once converted, even an empty set is deliberate. Do not recreate removed reads.
            $table->boolean('issues_mapped')->default(false);
        });
        Schema::table('undated_issue_reads', function (Blueprint $table) {
            $table->foreignId('play_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    /** A downgrade loses the link to the original attempt and which counters were already converted. */
    public function down(): void
    {
        Schema::table('undated_issue_reads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('play_id');
        });
        Schema::table('plays', function (Blueprint $table) {
            $table->dropColumn('issues_mapped');
        });
    }
};
