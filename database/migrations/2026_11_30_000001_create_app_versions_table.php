<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The versions of VideTrack that started on this database. The backup taken before an upgrade is named after the
 * version that ran last, the one to go back to; an older build refusing the database can name the newer one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_versions', function (Blueprint $table) {
            $table->string('version')->primary();
            $table->timestamp('last_started_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_versions');
    }
};
