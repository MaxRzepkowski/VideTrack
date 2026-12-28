<?php

use App\Catalog\MediaKind;
use App\Enums\WebhookDeliveryStatus;
use App\Integrations\Scrobble\Data\ScrobbleEvent;
use App\Integrations\Scrobble\DeliveryNote;
use App\Integrations\Scrobble\ScrobbleEventKind;
use App\Integrations\Scrobble\ScrobbleIntake;
use App\Jobs\ProcessScrobbleEvent;
use App\Models\MediaItem;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Support\ExternalServiceException;
use App\Tasks\Maintenance\Checks\ExpiredDataCleanup;
use App\Tasks\Maintenance\MaintenanceChecks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['queue.default' => 'database']);
    $this->user = User::factory()->create();
    $this->endpoint = fakeScrobbleEndpoint($this->user);
    $this->event = new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Movie, ['tmdb' => '603']);
    $this->intake = app(ScrobbleIntake::class);
});

function rotateScrobbleLog(): void
{
    app(MaintenanceChecks::class)->perform((string) Str::uuid(), [ExpiredDataCleanup::CODE]);
}

test('a queued viewing survives log rotation and a worker restart', function (bool $rotate) {
    MediaItem::factory()->movie()->create(['provider_ref' => '603']);
    $arrived = now()->toImmutable();
    expect($this->intake->take($this->endpoint, $this->event, 'one'))->toBeTrue();
    $delivery = $this->endpoint->deliveries()->sole();
    $kept = config()->integer('tracker.retention.webhook_deliveries_per_endpoint');
    foreach (range(1, $kept) as $ignored) {
        $this->endpoint->deliveries()->create(['status' => WebhookDeliveryStatus::Ignored]);
    }

    expect(Queue::connection('database')->pop())->not->toBeNull();
    if ($rotate) {
        rotateScrobbleLog();
    }
    $this->travel(2)->minutes();
    $this->artisan('vide:queue:recover')->assertSuccessful();
    workOnce();

    expect($this->user->plays()->sole()->watched_at->equalTo($arrived))->toBeTrue()
        ->and($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Accepted)
        ->and(DB::table('jobs')->count())->toBe(0);
})->with(['control' => [false], 'with rotation' => [true]]);

test('a failed delivery write does not consume a retransmission', function () {
    $failOnce = true;
    WebhookDelivery::creating(function () use (&$failOnce) {
        if ($failOnce) {
            $failOnce = false;
            throw new RuntimeException('Transient storage error');
        }
    });
    $take = fn () => $this->intake->take($this->endpoint, $this->event, 'same');
    expect($take)->toThrow(RuntimeException::class, 'Transient storage error');
    expect(DB::table('jobs')->count())->toBe(0)
        ->and($take())->toBeTrue()
        ->and(DB::table('jobs')->count())->toBe(1);
});

test('the queue and receipt roll back together when queuing fails', function () {
    $failOnce = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$failOnce) {
        if ($failOnce && str_starts_with($sql, 'insert into "jobs"')) {
            $failOnce = false;
            throw new RuntimeException('Queue unavailable');
        }
    });

    $take = fn () => $this->intake->take($this->endpoint, $this->event, 'same');
    expect($take)->toThrow(RuntimeException::class, 'Queue unavailable');
    expect(DB::table('jobs')->count())->toBe(0)
        ->and($this->endpoint->deliveries()->count())->toBe(0)
        ->and($take())->toBeTrue()
        ->and($take())->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe(1);
});

test('a transient processing failure stays eligible for a retry past log expiry', function () {
    Http::fake(['*' => Http::response([], 503)]);
    Queue::fake();
    $this->intake->take($this->endpoint, $this->event, 'first');
    $job = Queue::pushed(ProcessScrobbleEvent::class)->sole();
    expect(fn () => app()->call([$job, 'handle']))->toThrow(ExternalServiceException::class);
    $this->travel(config()->integer('tracker.retention.webhook_deliveries_days') + 1)->days();
    rotateScrobbleLog();
    expect($this->endpoint->deliveries()->sole()->message)->toBe(DeliveryNote::ProcessingFailed->value);

    $job->failed(new RuntimeException);
    rotateScrobbleLog();
    expect($this->endpoint->deliveries()->count())->toBe(0);
});

test('a deleted endpoint discards a pending scrobble', function () {
    $this->intake->take($this->endpoint, $this->event, 'first');
    $this->endpoint->delete();
    workOnce();
    expect(DB::table('jobs')->count())->toBe(0)
        ->and($this->user->plays()->count())->toBe(0);
});

test('a job queued before retry markers still owns its delivery until the queue drains', function () {
    MediaItem::factory()->movie()->create(['provider_ref' => '603']);
    $attributes = [
        'status' => WebhookDeliveryStatus::Error,
        'message' => DeliveryNote::ProcessingFailed->value,
        'created_at' => now()->subDays(config()->integer('tracker.retention.webhook_deliveries_days') + 1),
    ];
    $pending = $this->endpoint->deliveries()->create($attributes);
    $this->endpoint->deliveries()->create($attributes);
    ProcessScrobbleEvent::dispatch($pending->id, $this->event);
    rotateScrobbleLog();
    workOnce();

    expect($pending->refresh()->status)->toBe(WebhookDeliveryStatus::Accepted)
        ->and($this->user->plays()->count())->toBe(1);

    rotateScrobbleLog();
    expect($this->endpoint->deliveries()->count())->toBe(0);
});

test('each endpoint rotates only its finished deliveries, even when the newest one is pending', function () {
    config(['tracker.retention.webhook_deliveries_per_endpoint' => 1]);
    $other = fakeScrobbleEndpoint($this->user);
    $this->endpoint->deliveries()->create(['status' => WebhookDeliveryStatus::Accepted]);
    $recent = $this->endpoint->deliveries()->create(['status' => WebhookDeliveryStatus::Ignored]);
    $this->intake->take($this->endpoint, $this->event, 'sample');
    $this->intake->take($other, $this->event, 'sample');
    rotateScrobbleLog();

    expect($this->endpoint->deliveries()->count())->toBe(2)
        ->and($recent->fresh())->not->toBeNull()
        ->and($other->deliveries()->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(2);
});

test('a receipt outlives the log entry but expires at the end of the delivery window', function () {
    MediaItem::factory()->movie()->create(['provider_ref' => '603']);
    config(['tracker.retention.webhook_deliveries_per_endpoint' => 1]);
    $take = fn () => $this->intake->take($this->endpoint, $this->event, 'same');
    expect($take())->toBeTrue();
    workOnce();
    $this->endpoint->deliveries()->create(['status' => WebhookDeliveryStatus::Ignored]);
    rotateScrobbleLog();
    expect($this->endpoint->deliveries()->sole()->status)->toBe(WebhookDeliveryStatus::Ignored)
        ->and($take())->toBeFalse();

    $this->travel(ScrobbleIntake::DEDUP_SECONDS)->seconds();
    expect($take())->toBeTrue()
        ->and(DB::table('jobs')->count())->toBe(1);

    $this->travel(ScrobbleIntake::DEDUP_SECONDS)->seconds();
    rotateScrobbleLog();
    expect(DB::table('scrobble_receipts')->count())->toBe(0);
});

test('two overlapping requests for the same body queue just one delivery', function () {
    $take = fn () => $this->intake->take($this->endpoint, $this->event, 'same');
    $repeat = null;
    WebhookDelivery::creating(function (WebhookDelivery $delivery) use ($take, &$repeat) {
        if ($delivery->status === WebhookDeliveryStatus::Received && $repeat === null) {
            $repeat = true;
            $repeat = $take();
        }
    });

    expect($take())->toBeTrue()
        ->and($repeat)->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and($this->endpoint->deliveries()->where('status', WebhookDeliveryStatus::Received)->count())->toBe(1);
});

test('a late failure cannot free another delivery of the same body', function () {
    Queue::fake();
    $take = fn () => $this->intake->take($this->endpoint, $this->event, 'same');
    expect($take())->toBeTrue();
    $first = Queue::pushed(ProcessScrobbleEvent::class)->sole();
    $this->travel(ScrobbleIntake::DEDUP_SECONDS)->seconds();
    expect($take())->toBeTrue();
    $first->failed(new RuntimeException);

    expect($take())->toBeFalse();
    Queue::assertPushed(ProcessScrobbleEvent::class, 2);
});

test('a retransmission resumes a synchronous delivery interrupted before settlement', function (bool $dated) {
    config(['queue.default' => 'sync']);
    $arrived = now()->toImmutable();
    $expected = $dated ? $arrived->subHour() : $arrived;
    $event = $dated ? $this->event->datedOnArrival($expected) : $this->event;
    MediaItem::factory()->movie()->create(['provider_ref' => '603']);
    $take = fn () => $this->intake->take($this->endpoint, $event, 'same');

    $real = Queue::getFacadeRoot();
    Queue::fake();
    $take();
    $original = Queue::pushed(ProcessScrobbleEvent::class)->sole();
    Queue::swap($real);
    $delivery = $this->endpoint->deliveries()->sole();
    $this->travel(2)->minutes();
    rotateScrobbleLog();

    expect($take())->toBeTrue();
    app()->call([$original, 'handle']);
    expect($this->user->plays()->sole()->watched_at->equalTo($expected))->toBeTrue()
        ->and($this->endpoint->deliveries()->sole()->id)->toBe($delivery->id)
        ->and($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Accepted)
        ->and($take())->toBeFalse();
})->with(['arrival time' => [false], 'sender time' => [true]]);

test('a late synchronous lookup failure cannot overwrite the success of an overlapping retry', function () {
    config(['queue.default' => 'sync']);
    $take = fn () => $this->intake->take($this->endpoint, $this->event, 'same');
    $repeat = null;
    Http::fake(function () use ($take, &$repeat) {
        if ($repeat === null) {
            MediaItem::factory()->movie()->create(['provider_ref' => '603']);
            $repeat = $take();
        }

        return Http::response([], 503);
    });

    expect($take)->toThrow(ExternalServiceException::class)
        ->and($repeat)->toBeTrue()
        ->and($this->user->plays()->count())->toBe(1)
        ->and($this->endpoint->deliveries()->sole()->status)->toBe(WebhookDeliveryStatus::Accepted)
        ->and($this->endpoint->refresh()->last_error)->toBeNull()
        ->and($take())->toBeFalse();
});

test('an overlapping failure cannot silently acknowledge an unrecorded synchronous viewing', function () {
    config(['queue.default' => 'sync']);
    MediaItem::factory()->movie()->create(['provider_ref' => '603']);
    $take = fn () => $this->intake->take($this->endpoint, $this->event, 'same');
    $real = Queue::getFacadeRoot();
    Queue::fake();
    $take();
    $original = Queue::pushed(ProcessScrobbleEvent::class)->sole();
    Queue::swap($real);

    $failOnce = true;
    DB::connection()->beforeExecuting(function (string $sql) use ($original, &$failOnce) {
        if ($failOnce && str_starts_with($sql, 'select exists(select * from "webhook_deliveries"')) {
            $failOnce = false;
            $original->failed(new RuntimeException);
        }
    });

    expect($take)->toThrow(RuntimeException::class, 'The synchronous delivery lost its receipt.')
        ->and($this->user->plays()->count())->toBe(0)
        ->and($take())->toBeTrue()
        ->and($this->user->plays()->count())->toBe(1);
});

test('an expired interrupted synchronous delivery can rotate while a queued job remains protected', function () {
    $this->intake->take($this->endpoint, $this->event, 'queued');
    $queued = $this->endpoint->deliveries()->sole();
    config(['queue.default' => 'sync']);
    Queue::fake();
    expect($this->intake->take($this->endpoint, $this->event, 'queued'))->toBeFalse();
    $this->intake->take($this->endpoint, $this->event, 'interrupted');
    $interrupted = $this->endpoint->deliveries()->latest('id')->firstOrFail();
    $this->travel(ScrobbleIntake::DEDUP_SECONDS)->seconds();
    rotateScrobbleLog();
    expect($interrupted->refresh()->status)->toBe(WebhookDeliveryStatus::Error)
        ->and($interrupted->message)->toBe(DeliveryNote::ProcessingFailed->value);

    $this->travel(config()->integer('tracker.retention.webhook_deliveries_days') + 1)->days();
    rotateScrobbleLog();
    expect($this->endpoint->deliveries()->sole()->id)->toBe($queued->id)
        ->and(DB::table('jobs')->count())->toBe(1);
});

test('a synchronous outage releases only the failed receipt and never locks the database during a request', function () {
    config(['queue.default' => 'sync']);
    $depth = DB::transactionLevel();
    Http::fake(function () use ($depth) {
        expect(DB::transactionLevel())->toBe($depth);

        return Http::response([], 503);
    });
    $take = fn () => $this->intake->take($this->endpoint, $this->event, 'same');
    expect($take)->toThrow(ExternalServiceException::class);
    expect($this->endpoint->deliveries()->sole()->status)->toBe(WebhookDeliveryStatus::Error);

    MediaItem::factory()->movie()->create(['provider_ref' => '603']);
    expect($take())->toBeTrue()
        ->and($this->user->plays()->count())->toBe(1);
});

test('a failure before settlement does not commit a play without its delivery', function () {
    MediaItem::factory()->movie()->create(['provider_ref' => '603']);
    Queue::fake();
    $this->intake->take($this->endpoint, $this->event, 'one');
    $job = Queue::pushed(ProcessScrobbleEvent::class)->sole();

    $failOnce = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$failOnce) {
        if ($failOnce && str_starts_with($sql, 'update "webhook_deliveries"')) {
            $failOnce = false;
            throw new RuntimeException('Settlement failed');
        }
    });

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'Settlement failed');
    expect($this->user->plays()->count())->toBe(0);
    app()->call([$job, 'handle']);
    $job->failed(new RuntimeException);
    app()->call([$job, 'handle']);
    expect($this->user->plays()->count())->toBe(1)
        ->and($this->endpoint->deliveries()->sole()->status)->toBe(WebhookDeliveryStatus::Accepted);
});
