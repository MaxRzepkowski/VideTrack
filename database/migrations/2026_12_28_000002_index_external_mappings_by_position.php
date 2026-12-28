<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('external_id_mappings', function (Blueprint $table) {
            $table->index('provider_ref');
        });
    }

    public function down(): void
    {
        Schema::table('external_id_mappings', function (Blueprint $table) {
            $table->dropIndex(['provider_ref']);
        });
    }
};
