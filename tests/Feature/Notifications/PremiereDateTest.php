<?php

use App\Actions\Media\SendMediaNotification;
use App\Integrations\OutgoingWebhooks\WebhookMessages;
use App\Models\User;
use App\Notifications\Channels\ChannelMessages;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

test('a premiere keeps its release day when the next morning digest reaches Tokyo', function (string $locale, string $label, string $today) {
    instanceTimezone('UTC');
    Http::fake(['discord.com/*' => Http::response(null, 204)]);
    $user = User::factory()->create(['locale' => $locale, 'preferences' => ['timezone' => 'Asia/Tokyo']]);
    discordChannel($user);

    $this->travelTo('2026-07-21 23:00:00'); // 08:00 on July 22 in Tokyo.
    runChannelDigests();
    $this->travelTo('2026-07-22 05:30:00');
    app(SendMediaNotification::class)->execute($user, premiereEvent());

    $this->travelTo('2026-07-22 23:00:00'); // 08:00 on July 23 in Tokyo.
    runChannelDigests();

    Http::assertSentCount(1);
    expect(Http::recorded()->sole()[0]['content'])->toContain('Dune', $label)->not->toContain($today);
})->with([
    ['en', 'Release date: July 22, 2026', 'Out today'],
    ['pl', 'Premiera 22 lipca 2026', 'Dziś premiera'],
]);

test('the same premiere changes wording at the reader’s midnight, without changing its stored date', function (string $locale, string $today, string $label, string $title) {
    instanceTimezone('UTC');
    $this->travelTo('2026-07-22 14:59:59');
    $user = User::factory()->create(['locale' => $locale, 'preferences' => ['timezone' => 'Asia/Tokyo']]);
    $event = premiereEvent();
    app(SendMediaNotification::class)->execute($user, $event);
    $notification = $user->notifications()->sole();
    $messages = app(ChannelMessages::class);
    $webhooks = app(WebhookMessages::class);

    $this->actingAs($user)->getJson(route('notifications.feed'))
        ->assertJsonPath('recent.0.label', $today)
        ->assertJsonPath('recent.0.title', "$today: Dune");
    expect($messages->message($event, $user)->title)->toBe("$today: Dune")
        ->and($webhooks->notification($notification, $user)->data['notification']['title'])->toBe("$today: Dune");

    $this->travelTo('2026-07-22 15:00:00');
    $this->getJson(route('notifications.feed'))
        ->assertJsonPath('recent.0.label', $label)
        ->assertJsonPath('recent.0.title', $title);
    expect($messages->message($event, $user)->title)->toBe($title)
        ->and($webhooks->notification($notification, $user)->data['notification']['title'])->toBe($title);

    $this->get(route('notifications.index'))->assertInertia(fn ($page) => $page
        ->where('entries.0.title', $title)
        ->where('entries.0.label', $label));
    $this->get(route('notifications.show', ['notification' => $notification->id]))
        ->assertInertia(fn ($page) => $page->where('notification.label', $label));

    Sanctum::actingAs($user, ['read']);
    $this->getJson(route('api.v1.notifications.index'))
        ->assertJsonPath('data.0.label', $label)
        ->assertJsonPath('data.0.title', $title)
        ->assertJsonPath('data.0.data.date', '2026-07-22');
})->with([
    ['en', 'Out today', 'Out now', 'Dune – release date: July 22, 2026'],
    ['pl', 'Dziś premiera', 'Już po premierze', 'Dune – premiera 22 lipca 2026'],
]);

test('a premiere still ahead in the reader’s timezone is not marked as available', function () {
    instanceTimezone('UTC');
    $this->travelTo('2026-07-22 01:00:00');
    $user = User::factory()->create(['locale' => 'en', 'preferences' => ['timezone' => 'America/Los_Angeles']]);
    app(SendMediaNotification::class)->execute($user, premiereEvent());

    $this->actingAs($user)->getJson(route('notifications.feed'))
        ->assertJsonPath('recent.0.label', 'Release date: July 22, 2026');
});
