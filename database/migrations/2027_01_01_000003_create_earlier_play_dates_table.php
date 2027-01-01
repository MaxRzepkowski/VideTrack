<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The dates an entry stood under before the user corrected them. A source
 * read again tells the entry by its old date, which is how it is recognised
 * instead of being logged a second time. Only a corrected entry has any.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('earlier_play_dates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('play_id')->constrained()->cascadeOnDelete();
            $table->timestamp('watched_at')->nullable();

            $table->index('play_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('earlier_play_dates');
    }
};
