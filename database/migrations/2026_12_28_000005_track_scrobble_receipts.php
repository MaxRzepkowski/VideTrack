<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->boolean('retrying')->nullable();
        });

        // A busy endpoint can rotate a finished delivery out of the log
        // before its sender stops retransmitting it.
        Schema::create('scrobble_receipts', function (Blueprint $table) {
            $table->foreignId('webhook_endpoint_id')->constrained()->cascadeOnDelete();
            $table->string('body_hash');
            $table->primary(['webhook_endpoint_id', 'body_hash']);
            $table->foreignId('webhook_delivery_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->timestamp('expires_at')->index();
        });
    }

    /** The delivery log survives, but a sender can repeat a recently accepted request. */
    public function down(): void
    {
        Schema::dropIfExists('scrobble_receipts');
        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->dropColumn('retrying');
        });
    }
};
