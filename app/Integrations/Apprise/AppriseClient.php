<?php

namespace App\Integrations\Apprise;

use App\Integrations\ServiceHttpClient;
use App\Support\Delivery\DeliveryAnswer;
use App\Support\Delivery\DeliveryHttpClient;
use App\Support\Payload;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use LogicException;

/**
 * Talks to the instance's apprise-api container: what services it delivers
 * to, and a message for the Apprise URL of a channel. Stateless: the URL
 * travels with every message and the container keeps nothing. Never throws —
 * it answers how the message was taken, so a dead channel fails no job.
 */
final readonly class AppriseClient
{
    private const TIMEOUT_SECONDS = 15;

    /** An "@" about to name somebody, in anything but a line that is our own link. */
    private const MENTION = '~^\s*https?://\S+$(*SKIP)(*FAIL)|@(?=\S)~mu';

    /** The URL is not one Apprise can use. */
    private const GONE = [400];

    /**
     * The services are asked for while a settings page renders: a container
     * that hangs must not hold the page, so this gets a short wait and no retry.
     */
    private const DETAILS_TIMEOUT_SECONDS = 3;

    public function __construct(private DeliveryHttpClient $delivery, private ServiceHttpClient $http) {}

    /**
     * What the container says about every service it delivers to: their
     * names, URL templates and the tokens those take. Null when it cannot be
     * asked.
     *
     * @return list<array<array-key, mixed>>|null
     */
    public function details(): ?array
    {
        try {
            $response = $this->http->request(timeoutSeconds: self::DETAILS_TIMEOUT_SECONDS)->get($this->url('/details/'), ['all' => 'yes']);
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful() ? Payload::list(Payload::map($response->json())['schemas'] ?? null) : null;
    }

    /**
     * Titles and names come from the catalog, so a message never pings: many
     * a service reads "@everyone" or "@all" in plain text as a call to the
     * whole channel, and an invisible character after the "@" keeps it text.
     */
    public function send(string $urls, string $title, string $body): DeliveryAnswer
    {
        // A 424 (the service behind the URL did not take it) stays a refusal:
        // whatever went through would arrive twice if asked again.
        return $this->delivery->deliver(self::TIMEOUT_SECONDS, self::GONE, fn (PendingRequest $request): Response => $request->asJson()->post($this->url('/notify'), [
            'urls' => $urls,
            'title' => $this->withoutMentions($title),
            'body' => $this->withoutMentions($body),
            'type' => 'info',
            'format' => 'text',
        ]));
    }

    private function withoutMentions(string $text): string
    {
        return preg_replace(self::MENTION, "@\u{200B}", $text) ?? throw new LogicException('A message is valid UTF-8.');
    }

    private function url(string $path): string
    {
        return rtrim(config()->string('tracker.apprise.url'), '/').$path;
    }
}
