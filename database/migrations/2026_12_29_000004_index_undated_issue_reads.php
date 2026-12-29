<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('undated_issue_reads', function (Blueprint $table) {
            $table->index('play_id');
            $table->index('media_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('undated_issue_reads', function (Blueprint $table) {
            $table->dropIndex(['media_item_id']);
            $table->dropIndex(['play_id']);
        });
    }
};
