<?php

use App\Accounts\Preferences\NotificationEvent;
use App\Notifications\MediaEventType;

test('every event answers to the switches that silence it, and only these to none', function () {
    $silent = array_filter(MediaEventType::cases(), fn (MediaEventType $type): bool => $type->preferences() === []);

    expect(array_values($silent))->toBe([MediaEventType::HomeRelease])
        ->and(MediaEventType::TitlesRemoved->preferences())->toBe([NotificationEvent::Removals])
        ->and(MediaEventType::CollectionRemoved->preferences())->toBe([NotificationEvent::Removals])
        ->and(MediaEventType::SeasonAnnounced->preferences())->toBe([NotificationEvent::ShowStatus])
        ->and(MediaEventType::DateChanged->preferences())->toBe([NotificationEvent::DateChanges])
        ->and(MediaEventType::TitleChanged->preferences())->toBe([NotificationEvent::TitleChanges])
        ->and(MediaEventType::EpisodesMoved->preferences())->toBe([NotificationEvent::DateChanges, NotificationEvent::Episodes]);
});
