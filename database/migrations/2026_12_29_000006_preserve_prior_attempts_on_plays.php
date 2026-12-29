<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plays', function (Blueprint $table) {
            $table->boolean('prior_attempt')->default(false);
        });
    }

    /** The entries and their dates survive a downgrade, but a prior drop can appear current again. */
    public function down(): void
    {
        Schema::table('plays', function (Blueprint $table) {
            $table->dropColumn('prior_attempt');
        });
    }
};
