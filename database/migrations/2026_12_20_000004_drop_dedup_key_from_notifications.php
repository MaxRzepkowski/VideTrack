<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The notification memory says what an account was told; a key unique per
 * notification would refuse the same date said again after it moved away
 * and back.
 *
 * `down()` brings the column back empty: the keys live in the memory.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropUnique(['notifiable_type', 'notifiable_id', 'dedup_key']);
            $table->dropColumn('dedup_key');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('dedup_key')->nullable();
            $table->unique(['notifiable_type', 'notifiable_id', 'dedup_key']);
        });
    }
};
