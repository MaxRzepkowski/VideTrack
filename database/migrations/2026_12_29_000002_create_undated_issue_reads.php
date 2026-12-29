<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('undated_issue_reads', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('media_item_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'media_item_id']);
        });
    }

    /** Earlier schemas cannot keep individual issue identities without a reading date. */
    public function down(): void
    {
        Schema::dropIfExists('undated_issue_reads');
    }
};
