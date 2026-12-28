<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** A digest can include the last two days of inbox entries. */
    private const DIGEST_DAYS = 2;

    public function up(): void
    {
        // Instant channels already received these messages from the old queue.
        // Leave the same account's daily channels free to send their own digest.
        $sent = DB::table('notifications as n')
            ->join('notification_channels as c', 'c.user_id', '=', 'n.notifiable_id')
            ->where('n.notifiable_type', 'App\Models\User')
            ->where('n.type', 'App\Notifications\MediaEvent')
            ->where('c.mode', 'instant')
            ->where('c.enabled', true)
            ->where('n.created_at', '>=', now()->subDays(self::DIGEST_DAYS))
            ->select(['c.id', 'n.id']);

        DB::table('notification_channel_deliveries')->insertOrIgnoreUsing(['notification_channel_id', 'notification_id'], $sent);
    }

    /** The old schema had no receipts. This also loses receipts for deliveries since the upgrade. */
    public function down(): void
    {
        DB::table('notification_channel_deliveries')->delete();
    }
};
