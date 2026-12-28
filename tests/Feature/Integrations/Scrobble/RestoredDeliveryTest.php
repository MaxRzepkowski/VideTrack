<?php

use App\Catalog\MediaKind;
use App\Enums\WebhookDeliveryStatus;
use App\Integrations\Scrobble\Data\ScrobbleEvent;
use App\Integrations\Scrobble\DeliveryNote;
use App\Integrations\Scrobble\ScrobbleEventKind;
use App\Integrations\Scrobble\ScrobbleIntake;
use App\Models\MediaItem;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Tasks\Backups\AfterRestore;
use Illuminate\Support\Facades\DB;

test('a restore releases only the receipts whose jobs it discards', function () {
    config(['queue.default' => 'database']);
    $user = User::factory()->create();
    $endpoint = fakeScrobbleEndpoint($user);
    $intake = app(ScrobbleIntake::class);
    $event = new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Movie, ['tmdb' => '603']);
    MediaItem::factory()->movie()->create(['provider_ref' => '603']);
    $intake->take($endpoint, $event, 'done');
    workOnce();
    $intake->take($endpoint, $event, 'interrupted');
    $intake->take($endpoint, $event, 'waiting');
    [$done, $interrupted, $waiting] = $endpoint->deliveries()->orderBy('id')->get()->all();
    $interrupted->update(['status' => WebhookDeliveryStatus::Error, 'message' => DeliveryNote::ProcessingFailed->value, 'retrying' => true]);

    app(AfterRestore::class)->settle(DB::getDefaultConnection(), null);

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($done->refresh()->status)->toBe(WebhookDeliveryStatus::Accepted)
        ->and($interrupted->refresh()->retrying)->toBeFalse()
        ->and($waiting->refresh()->status)->toBe(WebhookDeliveryStatus::Error)
        ->and($waiting->message)->toBe(DeliveryNote::ProcessingFailed->value)
        ->and($intake->take($endpoint, $event, 'done'))->toBeFalse()
        ->and($intake->take($endpoint, $event, 'waiting'))->toBeTrue()
        ->and($intake->take($endpoint, $event, 'interrupted'))->toBeTrue()
        ->and(DB::table('jobs')->count())->toBe(2);
});

test('a backup from before receipt tracking still closes discarded deliveries', function () {
    config(['queue.default' => 'database']);
    migratedScratchDatabase('legacy-delivery');
    $database = DB::connection('scratch');
    $database->getSchemaBuilder()->drop('scrobble_receipts');
    $database->getSchemaBuilder()->dropColumns('webhook_deliveries', 'retrying');
    $user = User::factory()->connection('scratch')->create();
    $endpoint = WebhookEndpoint::factory()->connection('scratch')->for($user)->create();
    $waiting = $endpoint->deliveries()->create(['status' => WebhookDeliveryStatus::Received]);
    $done = $endpoint->deliveries()->create(['status' => WebhookDeliveryStatus::Accepted]);

    app(AfterRestore::class)->settle('scratch', null);

    expect($waiting->refresh()->status)->toBe(WebhookDeliveryStatus::Error)
        ->and($waiting->message)->toBe(DeliveryNote::ProcessingFailed->value)
        ->and($done->refresh()->status)->toBe(WebhookDeliveryStatus::Accepted);
});
