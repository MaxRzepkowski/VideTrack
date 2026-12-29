<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A reference can outlive a closed attempt or be known before its issue exists locally. */
    public function up(): void
    {
        Schema::create('issue_read_references', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('media_item_id')->constrained()->cascadeOnDelete();
            $table->string('provider_ref');
            $table->string('state');
            $table->primary(['user_id', 'media_item_id', 'provider_ref']);
            $table->index('media_item_id');
        });
    }

    /** Earlier schemas cannot remember unresolved or individually withdrawn reads without a play. */
    public function down(): void
    {
        Schema::dropIfExists('issue_read_references');
    }
};
