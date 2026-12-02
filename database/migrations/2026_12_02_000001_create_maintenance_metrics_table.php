<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the maintenance checks measured, one row per measure per run: the instance's size and its clean-ups as
 * numbers, so the overview can say what changed since a week before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_metrics', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->bigInteger('value');
            $table->timestamp('recorded_at');
            $table->index(['code', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_metrics');
    }
};
