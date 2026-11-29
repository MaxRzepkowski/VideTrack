<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The episodes a user was seen playing in the last days, kept so one
 * stopped in its credits counts once the next one is seen to start: the
 * two reports arrive apart, and in either order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('playback_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('media_item_id')->constrained()->cascadeOnDelete();
            // The earliest moment the episode is known to have played; null for a stop that says only where it ended.
            $table->timestamp('began_at')->nullable();
            // Where a playback short of watched stopped, and the moment its viewing would carry; null for one that
            // can only follow another.
            $table->timestamp('stopped_at')->nullable();
            $table->timestamp('counts_at')->nullable();
            // The stop counted, or a later report of the same episode finished it.
            $table->boolean('counted')->default(false);
            $table->timestamp('created_at');

            $table->index(['user_id', 'stopped_at']);
            $table->index(['user_id', 'began_at']);
            $table->index(['user_id', 'created_at']);
            $table->index('media_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('playback_reports');
    }
};
