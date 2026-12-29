<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plays', function (Blueprint $table) {
            $table->json('pending_issue_refs')->nullable();
        });
    }

    /** A downgrade retains the resolved issues and loses the list of outstanding matches. */
    public function down(): void
    {
        Schema::table('plays', function (Blueprint $table) {
            $table->dropColumn('pending_issue_refs');
        });
    }
};
