<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Marks as dated by day the viewings already imported from the histories that
 * date by day alone: such a day is stored on its noon. The same imports date
 * some entries by the source's last activity, to the second, and one of those
 * on noon sharp would be marked too, which only widens how it is weighed. A
 * Yamtrack file may carry either, and its noon can be a real hour, so its
 * entries stay moments. `down()` reads every entry of these imports as a
 * moment again, the ones imported since too.
 */
return new class extends Migration
{
    /** The imports that date a viewing by its day alone, as they stamp their entries. */
    private const SOURCES = [
        'import:letterboxd', 'import:goodreads', 'import:storygraph', 'import:bookwyrm', 'import:hardcover',
        'import:mangabaka', 'import:anime-planet', 'import:librarything', 'import:grouvee', 'import:backloggd',
        'import:hltb', 'import:mal-xml', 'import:mal', 'import:anilist', 'import:kitsu',
    ];

    public function up(): void
    {
        DB::table('plays')
            ->whereIn('source', self::SOURCES)
            ->whereTime('watched_at', '12:00:00')
            ->update(['date_precision' => 'day']);
    }

    public function down(): void
    {
        DB::table('plays')->whereIn('source', self::SOURCES)->update(['date_precision' => 'exact']);
    }
};
