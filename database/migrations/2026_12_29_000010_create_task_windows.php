<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_windows', function (Blueprint $table) {
            $table->string('name')->primary();
            $table->timestamp('queued_at');
        });
    }

    /** A window whose history was cleared cannot be recovered on downgrade. */
    public function down(): void
    {
        Schema::dropIfExists('task_windows');
    }
};
