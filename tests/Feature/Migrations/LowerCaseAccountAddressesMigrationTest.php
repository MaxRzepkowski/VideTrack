<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

function lowerCaseAccountAddresses(): void
{
    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_18_000001_lower_case_account_addresses.php');
    $migration->up();
}

test('account addresses are lowered, letters beyond ASCII too, and reset links under another form go', function () {
    $alex = User::factory()->create(['email' => 'Alex@Example.com']);
    $emile = User::factory()->create(['email' => 'ÉMILE@example.com']);
    $sam = User::factory()->create(['email' => ' sam@example.com ']);
    $table = config()->string('auth.passwords.users.table');
    DB::table($table)->insert([
        ['email' => 'Alex@Example.com', 'token' => 'hash-of-alex', 'created_at' => now()],
        ['email' => 'ALEX@example.com', 'token' => 'other-hash-of-alex', 'created_at' => now()],
        ['email' => 'sam@example.com', 'token' => 'hash-of-sam', 'created_at' => now()],
    ]);

    lowerCaseAccountAddresses();

    expect($alex->refresh()->email)->toBe('alex@example.com')
        ->and($emile->refresh()->email)->toBe('émile@example.com')
        ->and($sam->refresh()->email)->toBe('sam@example.com')
        ->and(DB::table($table)->orderBy('email')->pluck('token', 'email')->all())
        ->toBe(['sam@example.com' => 'hash-of-sam']);
});

test('two accounts one address apart in case stop it, naming them, with nothing changed', function () {
    $first = User::factory()->create(['email' => 'Alex@Example.com']);
    $second = User::factory()->create(['email' => 'alex@example.com']);
    $other = User::factory()->create(['email' => 'Sam@Example.com']);

    expect(fn () => lowerCaseAccountAddresses())->toThrow(RuntimeException::class, "accounts {$first->id}, {$second->id}");

    expect($first->refresh()->email)->toBe('Alex@Example.com')
        ->and($other->refresh()->email)->toBe('Sam@Example.com');
});
