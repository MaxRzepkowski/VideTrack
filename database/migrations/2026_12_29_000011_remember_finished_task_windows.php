<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('task_windows')->insertUsing(['name', 'queued_at'], DB::table('task_runs')
            ->whereNull('user_id')
            ->whereIn('status', ['success', 'failure'])
            ->whereNotNull('finished_at')
            ->selectRaw('name, max(queued_at)')
            ->groupBy('name'));
    }

    /** The task history itself is unchanged. */
    public function down(): void
    {
        DB::table('task_windows')->delete();
    }
};
