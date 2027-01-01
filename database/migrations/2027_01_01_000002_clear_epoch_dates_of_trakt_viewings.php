<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Trakt writes a viewing with an unknown date as the Unix epoch. Entries
 * imported with that date lose it. The epoch is stored on the instance's own
 * clock, so it can fall on either side of midnight UTC. `down()` dates every
 * undated entry of this import by the epoch again, the ones imported since
 * too.
 */
return new class extends Migration
{
    private const SOURCE = 'import:trakt';

    public function up(): void
    {
        DB::table('plays')
            ->where('source', self::SOURCE)
            ->whereBetween('watched_at', ['1969-12-31 00:00:00', '1970-01-01 23:59:59'])
            ->update(['watched_at' => null, 'date_precision' => 'exact']);
    }

    public function down(): void
    {
        DB::table('plays')
            ->where('source', self::SOURCE)
            ->whereNull('watched_at')
            ->update(['watched_at' => '1970-01-01 00:00:00']);
    }
};
