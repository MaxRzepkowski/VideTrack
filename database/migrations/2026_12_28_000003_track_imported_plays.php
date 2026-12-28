<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('import_start_play_id')->nullable();
        });

        Schema::create('import_plays', function (Blueprint $table) {
            $table->foreignId('play_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignId('task_run_id')->index()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_plays');
        Schema::table('task_runs', function (Blueprint $table) {
            $table->dropColumn('import_start_play_id');
        });
    }
};
