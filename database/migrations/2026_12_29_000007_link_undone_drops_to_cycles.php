<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('undone_drops', function (Blueprint $table) {
            $table->foreignId('watch_cycle_id')->nullable()->constrained()->cascadeOnDelete();
            $table->index('watch_cycle_id');
        });
    }

    /** Earlier schemas cannot distinguish two drops with the same date in different cycles. */
    public function down(): void
    {
        Schema::table('undone_drops', function (Blueprint $table) {
            $table->dropIndex(['watch_cycle_id']);
            $table->dropConstrainedForeignId('watch_cycle_id');
        });
    }
};
