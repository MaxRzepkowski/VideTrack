<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * An e-mail channel sends to its account's address; an address kept in its
 * settings may be someone else's and nothing reads it, so it goes. Encrypts
 * the way the channel's `encrypted:array` cast does: the JSON of its settings
 * as one encrypted string, here empty.
 *
 * `down()` leaves the addresses gone: the channels deliver to the account's
 * address whichever way the schema stands.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('notification_channels')
            ->where('driver', 'mail')
            ->update(['config' => Crypt::encryptString(json_encode([], JSON_THROW_ON_ERROR))]);
    }

    public function down(): void {}
};
