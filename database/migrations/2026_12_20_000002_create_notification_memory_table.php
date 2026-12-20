<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each account was already told, apart from its inbox: clearing or
 * deleting notifications must not make the same news come again. A fact is
 * one row under its event key; a value that can change back (a release
 * date, a show's status) is one row per subject holding the last key said.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_memory', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('key');
            $table->string('value')->nullable();
            $table->timestamp('said_at');
            // A passing fact (a day's release, a title gone) is kept as long as the inbox keeps notifications.
            $table->timestamp('forget_at')->nullable()->index();
            $table->unique(['user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_memory');
    }
};
