<?php

use App\Actions\Library\SetFollow;
use App\Actions\Media\SendMediaNotification;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\MediaSummary;
use App\Catalog\IssueCatalog;
use App\Enums\FollowMode;
use App\Integrations\OutgoingWebhooks\WebhookMessages;
use App\Models\MediaItem;
use App\Models\NotificationMemory;
use App\Models\User;
use App\Notifications\Channels\ChannelMessages;
use App\Notifications\Channels\ChannelText;
use App\Notifications\Events\IssueReleased;
use App\Notifications\Events\Released;
use App\Notifications\MediaEventType;
use App\Notifications\NotificationCopy;
use App\Support\PublicUrl;
use App\Tracking\Releases\ReleaseEntry;
use App\Tracking\Surfaces\TodaysReleases;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    enableComicsModule();
});

function releasedIssue(string $number = '500A', ?string $date = null, string $title = 'Signal'): ReleaseEntry
{
    return new ReleaseEntry(
        media: new MediaSummary(
            type: 'issue', ref: '42:93', provider: 'comicvine', title: $title,
            releaseDate: $date, number: 7, sourceId: '93', issueNumber: $number,
        ),
        rootId: 10, rootType: 'comic', showTitle: 'The Frontier',
    );
}

test('the morning run sends each new issue once, separately from episode and premiere preferences', function () {
    $series = MediaItem::factory()->comic()->create(['title' => 'The Frontier', 'provider_ref' => '42']);
    $today = today()->toDateString();
    app(IssueCatalog::class)->refresh($series, [
        new IssueEntry('77', '0', '#0', 0, $today),
        new IssueEntry('93', '500A', 'Signal', 1, $today),
        new IssueEntry('94', '501', 'Later', 2, today()->addDay()->toDateString()),
    ]);

    $preferences = ['notify_episodes' => false, 'notify_premieres' => false, 'notifications_release_mode' => 'none'];
    $reader = User::factory()->create(['preferences' => $preferences]);
    $quiet = User::factory()->create(['preferences' => $preferences + ['notify_issues' => false]]);
    $episodesOnly = User::factory()->create(['preferences' => ['notify_issues' => false]]);
    foreach ([$reader, $quiet, $episodesOnly] as $user) {
        app(SetFollow::class)->execute($user, $series, FollowMode::Follow);
    }

    $todayReleases = app(TodaysReleases::class);
    expect($todayReleases->wantedBy($reader))->toBeTrue()
        ->and($todayReleases->wantedBy($quiet))->toBeFalse()
        ->and($todayReleases->announce($reader, $today))->toBe(2)
        ->and($todayReleases->announce($episodesOnly, $today))->toBe(0)
        ->and($todayReleases->announce($reader, $today))->toBe(0);

    $notifications = $reader->notifications()->get();
    expect($notifications->pluck('data.event')->all())->toBe(['issue_released', 'issue_released'])
        ->and($notifications->pluck('data.media.extra.issueNumber')->all())->toEqualCanonicalizing(['0', '500A'])
        ->and($notifications->pluck('data.media.ref')->all())->toEqualCanonicalizing(['42:77', '42:93']);
    Http::assertNothingSent();
});

test('the series, printed number and issue link reach the bell, mail, digest, webhook and API', function (string $locale, string $label, string $headline) {
    $reader = User::factory()->create(['locale' => $locale]);
    $event = IssueReleased::of(releasedIssue());
    app(SendMediaNotification::class)->execute($reader, $event);
    $notification = $reader->notifications()->sole();
    $href = route('issue.details', ['ref' => '42', 'issue' => '93']);
    $url = PublicUrl::to(route('issue.details', ['ref' => '42', 'issue' => '93'], absolute: false));
    $this->actingAs($reader)->getJson(route('notifications.feed'))
        ->assertOk()->assertJsonPath('recent.0.subject', 'The Frontier')
        ->assertJsonPath('recent.0.label', $label)->assertJsonPath('recent.0.title', $headline)
        ->assertJsonPath('recent.0.facts', ['#500A', 'Signal'])->assertJsonPath('recent.0.href', $href);

    $webhook = app(WebhookMessages::class)->notification($notification, $reader)->data['notification'];
    $messages = app(ChannelMessages::class);
    $message = $messages->message($event, $reader);
    $digest = $messages->digest(collect([$notification]), $reader);
    $text = app(ChannelText::class);
    expect($webhook['href'])->toBe($href)
        ->and($webhook['detail'])->toBe(['#500A', 'Signal'])
        ->and($message->title)->toBe($headline)
        ->and($text->message($message))->toContain('#500A', 'Signal', $url)
        ->and($text->digest($digest))->toContain('The Frontier', $label, '#500A', 'Signal', $url);

    Sanctum::actingAs($reader, ['read']);
    $this->getJson(route('api.v1.notifications.index'))
        ->assertOk()->assertJsonPath('data.0.event', 'issue_released')
        ->assertJsonPath('data.0.href', $href)->assertJsonPath('data.0.data.media.extra.issueNumber', '500A');
    Http::assertNothingSent();
})->with([
    ['en', 'New issue', 'New issue of The Frontier'],
    ['pl', 'Nowy zeszyt', 'Nowy zeszyt serii „The Frontier”'],
]);

test('a calendar correction cannot reannounce an issue discovered without a date even after clearing the inbox', function () {
    $reader = User::factory()->create();
    $entry = releasedIssue('0', null, '#0');
    $first = IssueReleased::of($entry);
    $later = Released::of(releasedIssue('0A', '2026-10-10'), '2026-10-10');
    $send = app(SendMediaNotification::class);

    expect($first->type)->toBe(MediaEventType::IssueReleased)
        ->and($first->date)->toBeNull()
        ->and(app(NotificationCopy::class)->detail($first, 'en'))->toBe(['#0'])
        ->and($later->date)->toBe('2026-10-10')
        ->and($later->key)->toBe($first->key)
        ->and($send->execute($reader, $first))->toBeTrue();
    $reader->notifications()->delete();
    expect(NotificationMemory::query()->where('user_id', $reader->id)->sole()->forget_at)->toBeNull()
        ->and($send->execute($reader, $later))->toBeFalse()
        ->and($reader->notifications()->count())->toBe(0)
        ->and($send->execute(User::factory()->create(), $later))->toBeTrue();
});
