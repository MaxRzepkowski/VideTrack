<?php

namespace App\Catalog\Providers\Hardcover;

use App\Catalog\ProviderCacheContext;
use App\Catalog\ProviderException;
use App\Catalog\ProviderHealth;
use App\Catalog\ProviderKeyRejected;
use App\Catalog\ProviderRejected;
use App\Catalog\Providers\Concerns\MakesCachedRequests;
use App\Catalog\Providers\Concerns\SendsHttpRequests;
use App\Catalog\Providers\Concerns\ThrottlesRequests;
use App\Support\Payload;
use Illuminate\Support\Str;

/**
 * Thin HTTP client for the Hardcover GraphQL API. All requests go through
 * the response cache — the personal API key never reaches the browser —
 * and a client-side rate limit under Hardcover's 60 req/min.
 */
class HardcoverClient
{
    /** The setting the operator writes the key under. */
    public const KEY_VARIABLE = 'HARDCOVER_API_KEY';

    use MakesCachedRequests;
    use SendsHttpRequests;
    use ThrottlesRequests;

    private const RATE_LIMIT_PER_MINUTE = 55;

    /**
     * What Hasura, the engine behind the API, calls a key it does not take
     * and a query it will not run (`extensions.code`; graphql-engine,
     * Hasura.Base.Error). Asking the same again would change nothing. Any
     * other code may pass, or be about one title's values alone, so it is
     * told as a failure.
     */
    private const KEY_REFUSALS = ['access-denied', 'invalid-jwt', 'jwt-invalid-claims', 'jwt-missing-role-claims'];

    private const QUERY_REFUSALS = [
        'bad-request', 'invalid-json', 'invalid-params', 'not-supported', 'parse-failed',
        'permission-denied', 'permission-error', 'unexpected-payload', 'validation-failed',
    ];

    public function __construct(
        private readonly ProviderCacheContext $cacheContext,
        private readonly ProviderHealth $health,
    ) {}

    /**
     * Cached GraphQL query. TTL in seconds; keys are derived from the query
     * + variables so the same request within the TTL never hits Hardcover
     * twice.
     *
     * @param  array<string, mixed>  $variables
     * @param  string|null  $requireKey  dot-path (e.g. 'search.results.hits')
     *                                   whose emptiness marks a degraded reply
     *                                   that must NOT be cached, so the next
     *                                   request self-heals; detail lookups pass
     *                                   null and always cache.
     * @return array<string, mixed> the response's `data` object
     */
    public function query(string $graphql, array $variables, int $ttl, ?string $requireKey = null): array
    {
        $key = $this->cacheKey(HardcoverProvider::CODE, $graphql, $variables);

        return Payload::named($this->cached(
            $key,
            $ttl,
            fn (): array => $this->fetch($graphql, $variables),
            $requireKey === null ? null : fn (mixed $data): bool => empty(data_get($data, $requireKey)),
        ));
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function fetch(string $graphql, array $variables): array
    {
        $this->throttle('Hardcover', 'hardcover-api', self::RATE_LIMIT_PER_MINUTE, 60);

        return $this->health->watch(HardcoverProvider::CODE, fn (): array => $this->send($graphql, $variables));
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function send(string $graphql, array $variables): array
    {
        $response = $this->guardConnection('Hardcover', fn () => $this->httpClient()
            ->withToken($this->apiKey())
            ->post(config()->string('tracker.hardcover.endpoint'), [
                'query' => $graphql,
                'variables' => (object) $variables,
            ]));

        if ($response->failed()) {
            throw $this->failure($response, 'Hardcover', 'graphql');
        }

        // GraphQL transports errors in a 200 body.
        $error = Payload::list($response->json('errors'))[0] ?? null;

        if ($error !== null) {
            $reason = Str::limit(Payload::text($error, 'message'), self::REASON_LENGTH);
            $code = Payload::string(Payload::map($error['extensions'] ?? null), 'code');

            throw match (true) {
                in_array($code, self::KEY_REFUSALS, true) => new ProviderKeyRejected('tasks.provider_refuses_the_key', ['provider' => 'Hardcover', 'status' => $response->status(), 'reason' => $reason]),
                in_array($code, self::QUERY_REFUSALS, true) => new ProviderRejected('catalog.service_refused_the_query', ['service' => 'Hardcover', 'status' => $response->status(), 'reason' => $reason]),
                default => new ProviderException('catalog.service_answered_with_an_error', ['service' => 'Hardcover', 'status' => $response->status(), 'reason' => $reason]),
            };
        }

        return Payload::named($response->json('data'));
    }

    /**
     * One query past the cache, as a probe of whether Hardcover answers and takes the key.
     *
     * @param  array<string, mixed>  $variables
     */
    public function probe(string $graphql, array $variables): void
    {
        $this->fetch($graphql, $variables);
    }

    /** Hardcover's account page shows a key as a whole header; a key pasted with its "Bearer " is the same key. */
    public static function bareKey(string $key): string
    {
        return (string) preg_replace('/^Bearer\s+/i', '', trim($key));
    }

    private function apiKey(): string
    {
        return self::bareKey($this->credential('tracker.hardcover.api_key', self::KEY_VARIABLE));
    }
}
