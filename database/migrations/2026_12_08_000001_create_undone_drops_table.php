<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The drops the user took back (resumed the title, cleared its status): the
 * entry leaves the history, and this remembers it, so a source read again
 * that still tells the same drop does not bring it back. It goes with its
 * title: one nobody holds any more is let go of whole.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('undone_drops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('media_item_id')->constrained()->cascadeOnDelete();
            $table->timestamp('dropped_at');
            $table->timestamp('undone_at');

            $table->index(['user_id', 'media_item_id']);
            $table->index('media_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('undone_drops');
    }
};
