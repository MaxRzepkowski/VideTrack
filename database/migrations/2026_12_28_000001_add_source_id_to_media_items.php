<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_items', function (Blueprint $table) {
            $table->string('source_id')->nullable();
            $table->unique(['provider', 'type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::table('media_items', function (Blueprint $table) {
            $table->dropUnique(['provider', 'type', 'source_id']);
            $table->dropColumn('source_id');
        });
    }
};
