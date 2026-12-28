<?php

use App\Integrations\WebPush\Data\WebPushMessage;
use App\Integrations\WebPush\WebPushMessages;
use App\Notifications\Channels\ChannelText;
use Minishlink\WebPush\Encryption;

test('a push keeps the whole body at the byte limit and shortens it one byte later', function () {
    $messages = new WebPushMessages(new ChannelText);
    $message = fn (string $body) => new WebPushMessage('Title', $body, 'https://example.test/title', '/icon.png', 1);
    $space = Encryption::MAX_PAYLOAD_LENGTH - strlen($messages->payload($message('')));
    $body = str_repeat('a', $space);

    $exact = $messages->payload($message($body));
    $longer = $messages->payload($message($body.'b'));

    expect(strlen($exact))->toBe(Encryption::MAX_PAYLOAD_LENGTH)
        ->and(json_decode($exact, true, flags: JSON_THROW_ON_ERROR)['body'])->toBe($body)
        ->and(strlen($longer))->toBe(Encryption::MAX_PAYLOAD_LENGTH)
        ->and(json_decode($longer, true, flags: JSON_THROW_ON_ERROR)['body'])->toBe(substr($body, 0, -strlen('…')).'…');
});

test('a shortened push body keeps whole characters and accounts for escaped JSON', function (string $character) {
    $message = new WebPushMessage('Title', str_repeat($character, Encryption::MAX_PAYLOAD_LENGTH), 'https://example.test/title', '/icon.png', 1);
    $json = (new WebPushMessages(new ChannelText))->payload($message);
    $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    $prefix = substr($payload['body'], 0, -strlen('…'));

    expect(strlen($json))->toBeLessThanOrEqual(Encryption::MAX_PAYLOAD_LENGTH)
        ->and($payload['body'])->toEndWith('…')
        ->and($prefix)->not->toBeEmpty()
        ->and(str_replace($character, '', $prefix))->toBe('')
        ->and($payload['title'])->toBe($message->title)
        ->and($payload['url'])->toBe($message->url)
        ->and($payload['icon'])->toBe($message->icon)
        ->and($payload['timestamp'])->toBe($message->timestamp);
})->with(['あ', '🧑🏽‍🚀', "e\u{301}", '"', "\n", '\\']);

test('a long headline or cover keeps the exact click target even when the body is omitted', function (?string $body) {
    $message = new WebPushMessage(
        str_repeat('🧑🏽‍🚀', 600), $body, 'https://example.test/title?tab=overview',
        'https://example.test/'.str_repeat('x', Encryption::MAX_PAYLOAD_LENGTH), 1,
    );
    $json = (new WebPushMessages(new ChannelText))->payload($message);
    $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect(strlen($json))->toBeLessThanOrEqual(Encryption::MAX_PAYLOAD_LENGTH)
        ->and($payload['title'])->toStartWith('🧑🏽‍🚀')->toEndWith('🧑🏽‍🚀…')
        ->and($payload['url'])->toBe($message->url)
        ->and($payload['body'])->toBeNull()
        ->and($payload['icon'])->toBe('/'.WebPushMessages::ICON);
})->with([null, 'Detail']);
