<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Removes the result kept under the `new-version` code, which no maintenance
 * check registers: the overview would still count it among the checks that
 * ran. `down()` leaves it gone: it held only what GitHub answered, which
 * opening About asks again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('maintenance_checks')->where('code', 'new-version')->delete();
    }

    public function down(): void {}
};
