<?php

use App\Integrations\OutgoingWebhooks\WebhookMessages;
use App\Notifications\MediaEvent;
use Illuminate\Support\Str;

test('the API, MCP and webhook keep the stored title apart from the inbox caption and headline', function (array $data, string $subject, string $headline) {
    $user = apiUser(['read']);
    $stored = $user->notifications()->create([
        'id' => (string) Str::uuid7(),
        'type' => MediaEvent::class,
        'data' => $data,
    ]);

    $entry = $this->getJson(route('api.v1.notifications.index'))->assertOk()
        ->assertJsonMissingPath('data.0.mediaTitle')
        ->assertJsonPath('data.0.subject', $subject)
        ->assertJsonPath('data.0.title', $headline)
        ->assertJsonPath('data.0.data', $data)
        ->json('data.0');

    mcpTool('get_notifications')
        ->assertJsonPath('result.structuredContent.data.0.subject', $subject)
        ->assertJsonPath('result.structuredContent.data.0.title', $headline)
        ->assertJsonPath('result.structuredContent.data.0.data.media.title', $data['media']['title'] ?? null)
        ->assertJsonMissingPath('result.structuredContent.data.0.readAt');
    $body = app(WebhookMessages::class)->notification($stored, $user)->body();
    expect(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['data']['notification'])->toBe($entry);
})->with([
    'premiere' => [
        ['event' => 'premiere', 'media' => ['title' => 'Orbit']],
        'Orbit', 'Out today: Orbit',
    ],
    'several episodes' => [
        [
            'event' => 'episode_aired', 'showTitle' => 'Orbit', 'media' => ['title' => 'Arrival'],
            'items' => [['title' => 'Arrival'], ['title' => 'Departure']],
        ],
        'Orbit', '2 new episodes of Orbit',
    ],
    'followed creator' => [
        ['event' => 'person_new_title', 'personName' => 'Alex', 'media' => ['title' => 'Orbit']],
        'Orbit', 'New title with Alex',
    ],
    'unknown event' => [
        ['event' => 'retired', 'media' => ['title' => 'Orbit']],
        'Orbit', 'Orbit',
    ],
    'missing title' => [
        ['event' => 'retired', 'media' => []],
        '', '',
    ],
]);
