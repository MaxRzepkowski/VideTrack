<?php

namespace App\Listeners;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;

/**
 * `/up` answers healthy only when the database can be read: an instance
 * without it serves nothing but errors. A table is read rather than
 * `select 1`, which SQLite answers without opening the file. What the
 * background processes or a provider are up to stays on the Instance page:
 * a dead provider does not make the container unhealthy.
 */
final readonly class ReadDatabaseForHealth
{
    public function handle(DiagnosingHealth $event): void
    {
        DB::table(config()->string('database.migrations.table'))->exists();
    }
}
