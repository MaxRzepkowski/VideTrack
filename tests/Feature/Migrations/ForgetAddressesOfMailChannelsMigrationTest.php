<?php

use App\Integrations\Mail\MailChannel;
use App\Models\NotificationChannel;
use Illuminate\Database\Migrations\Migration;

test('e-mail channels forget the address they kept, and other channels keep their settings', function () {
    $mail = NotificationChannel::factory()->create(['driver' => MailChannel::CODE, 'kind' => MailChannel::CODE, 'config' => ['address' => 'someone-else@example.com']]);
    $discord = NotificationChannel::factory()->create();
    $discordConfig = $discord->config;

    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_17_000001_forget_addresses_of_mail_channels.php');
    $migration->up();

    expect($mail->fresh()?->config)->toBe([])
        ->and($discord->fresh()?->config)->toBe($discordConfig);
});
