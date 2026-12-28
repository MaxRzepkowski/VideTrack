<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_channel_deliveries', function (Blueprint $table) {
            $table->foreignId('notification_channel_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('notification_id')->index()->constrained()->cascadeOnDelete();
            $table->primary(['notification_channel_id', 'notification_id']);
            $table->timestamp('pending_at')->nullable();
        });
    }

    /** Dropping the receipts loses knowledge of deliveries across mode changes. */
    public function down(): void
    {
        Schema::dropIfExists('notification_channel_deliveries');
    }
};
