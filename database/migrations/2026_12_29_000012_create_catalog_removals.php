<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_removals', function (Blueprint $table) {
            $table->foreignId('task_run_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('media_item_id')->index()->constrained()->cascadeOnDelete();
            $table->boolean('notified')->default(false);
            $table->unique(['task_run_id', 'user_id', 'media_item_id']);
        });
    }

    /** Pending removal notices cannot be recovered on downgrade. */
    public function down(): void
    {
        Schema::dropIfExists('catalog_removals');
    }
};
