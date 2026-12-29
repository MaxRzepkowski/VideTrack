<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A catalog write can precede both the full issue list and the release notification run. */
    public function up(): void
    {
        Schema::create('issue_release_checks', function (Blueprint $table) {
            $table->foreignId('media_item_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('previous_length')->nullable();
            $table->json('pending');
        });
    }

    /** Earlier builds cannot retry outstanding announcements or recover the pre-index length. */
    public function down(): void
    {
        Schema::dropIfExists('issue_release_checks');
    }
};
