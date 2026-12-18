<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every account's address in lower case and without surrounding spaces, the
 * one form sign-in, reset and the forms look it up by. Lowered in PHP rather
 * than with SQL `lower()`, which SQLite applies to ASCII letters only. Two
 * accounts whose addresses differ by case alone stop the migration before
 * anything changes: which one keeps the address is the operator's call, not
 * a guess made here.
 *
 * A pending reset link kept under an address in another form goes: links
 * live an hour, and asking again makes a new one.
 *
 * `down()` does not bring the capitals back: nothing kept them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $addresses = array_filter(DB::table('users')->pluck('email', 'id')->all(), is_string(...));
        $owners = [];

        foreach ($addresses as $id => $email) {
            $owners[$this->normalized($email)][] = $id;
        }

        $shared = array_filter($owners, fn (array $ids): bool => count($ids) > 1);

        if ($shared !== []) {
            $clashes = implode('; ', array_map(fn (array $ids): string => 'accounts '.implode(', ', $ids), $shared));

            throw new RuntimeException("Account addresses that differ only by case ({$clashes}). On the version you came from, change the address of all but one of each in its Settings → Profile, or delete the account with vide:user:delete, then upgrade again.");
        }

        DB::transaction(function () use ($addresses): void {
            foreach ($addresses as $id => $email) {
                if ($email !== $this->normalized($email)) {
                    DB::table('users')->where('id', $id)->update(['email' => $this->normalized($email)]);
                }
            }

            $resets = array_filter(DB::table('password_reset_tokens')->pluck('email')->all(), is_string(...));
            $stale = array_filter($resets, fn (string $email): bool => $email !== $this->normalized($email));

            DB::table('password_reset_tokens')->whereIn('email', $stale)->delete();
        });
    }

    public function down(): void {}

    private function normalized(string $email): string
    {
        return mb_strtolower(trim($email));
    }
};
