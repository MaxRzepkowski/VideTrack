<?php

namespace App\Integrations\WebPush;

use App\Integrations\WebPush\Data\WebPushMessage;
use App\Notifications\Channels\ChannelText;
use App\Notifications\Channels\Data\ChannelDigest;
use App\Notifications\Channels\Data\ChannelMessage;
use App\Support\PublicUrl;
use Closure;
use Illuminate\Support\Carbon;
use Minishlink\WebPush\Encryption;

/**
 * A notification and a day's digest as the device shows them: a headline,
 * a few lines under it, a picture, and the page a click opens.
 */
final readonly class WebPushMessages
{
    /** The app's own icon, for a message without a cover. */
    public const ICON = 'pwa-192x192.png';

    /** Lines of a digest a notification holds; a phone folds away what follows anyway. */
    public const DIGEST_LINES = 8;

    public function __construct(private ChannelText $text) {}

    public function message(ChannelMessage $message): WebPushMessage
    {
        return new WebPushMessage(
            title: $message->title,
            body: $message->detail,
            url: $message->url,
            icon: $message->imageUrl ?? PublicUrl::to(self::ICON),
            timestamp: Carbon::parse($message->writtenAt)->getTimestampMs(),
        );
    }

    /** The day in one notification, its lines without links: a click opens the notifications page. */
    public function digest(ChannelDigest $digest): WebPushMessage
    {
        $lines = [];

        foreach ($digest->sections as $section) {
            foreach ($section->lines as $line) {
                $lines[] = $this->text->digestLine($line);
            }
        }

        if (count($lines) > self::DIGEST_LINES) {
            $lines = [...array_slice($lines, 0, self::DIGEST_LINES), '…'];
        }

        return new WebPushMessage(
            title: $digest->heading,
            body: implode("\n", $lines),
            url: PublicUrl::to(route('notifications.index', absolute: false)),
            icon: PublicUrl::to(self::ICON),
            timestamp: now()->getTimestampMs(),
        );
    }

    /** The service limits bytes on the wire, including JSON escaping and links. */
    public function payload(WebPushMessage $message): string
    {
        $payload = $this->encode($message);
        if (strlen($payload) <= Encryption::MAX_PAYLOAD_LENGTH) {
            return $payload;
        }

        $withBody = fn (string $body): string => $this->encode(
            new WebPushMessage($message->title, $body, $message->url, $message->icon, $message->timestamp),
        );
        if ($message->body !== null && strlen($withBody('…')) <= Encryption::MAX_PAYLOAD_LENGTH) {
            return $this->shorten($message->body, $withBody);
        }

        // A cover or a headline alone can exhaust the budget. The worker
        // resolves local paths against its origin, so links never need cutting.
        $url = $message->url;
        $icon = '/'.self::ICON;
        if (strlen($this->encode(new WebPushMessage('…', null, $url, $icon, $message->timestamp))) > Encryption::MAX_PAYLOAD_LENGTH) {
            $url = route('notifications.index', absolute: false);
        }

        $withTitle = fn (string $title): string => $this->encode(
            new WebPushMessage($title, null, $url, $icon, $message->timestamp),
        );
        $headline = $withTitle($message->title);

        return strlen($headline) <= Encryption::MAX_PAYLOAD_LENGTH ? $headline : $this->shorten($message->title, $withTitle);
    }

    private function encode(WebPushMessage $message): string
    {
        return json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Find the longest prefix that fits with an ellipsis. Keep compound emoji
     * and combining marks together, even when a character takes several bytes.
     *
     * @param  Closure(string): string  $encode
     */
    private function shorten(string $text, Closure $encode): string
    {
        $low = 0;
        $high = min(strlen($text), Encryption::MAX_PAYLOAD_LENGTH);
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            $prefix = grapheme_substr($text, 0, $middle);
            if (strlen($encode($prefix.'…')) <= Encryption::MAX_PAYLOAD_LENGTH) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $encode(grapheme_substr($text, 0, $low).'…');
    }
}
