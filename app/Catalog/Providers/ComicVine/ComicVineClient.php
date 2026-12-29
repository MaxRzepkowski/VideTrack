<?php

namespace App\Catalog\Providers\ComicVine;

use App\Catalog\Data\IssueCredit;
use App\Catalog\ProviderBusy;
use App\Catalog\ProviderCacheContext;
use App\Catalog\ProviderException;
use App\Catalog\ProviderHealth;
use App\Catalog\ProviderKeyRejected;
use App\Catalog\ProviderRejected;
use App\Catalog\Providers\Concerns\MakesCachedRequests;
use App\Catalog\Providers\Concerns\SendsHttpRequests;
use App\Catalog\Providers\Concerns\ThrottlesRequests;
use App\Support\Payload;
use Closure;
use Illuminate\Cache\NullStore;
use Illuminate\Support\Facades\Cache;

/**
 * Thin HTTP client for the ComicVine API. All requests go through the
 * response cache — the api key never reaches the browser. ComicVine's quota
 * is tight (200 requests per resource per hour) and it detects request
 * velocity, so the client paces to 1 req/s and FAILS FAST once the local
 * hourly budget is spent instead of queueing a wait of minutes.
 */
class ComicVineClient
{
    /** The setting the operator writes the key under. */
    public const KEY_VARIABLE = 'COMICVINE_API_KEY';

    use MakesCachedRequests;
    use SendsHttpRequests;
    use ThrottlesRequests;

    /** Malformed URL, jsonp without a callback, bad filter, subscriber-only resource. */
    private const REFUSALS = [102, 103, 104, 105];

    /** "Invalid API Key". */
    private const KEY_REFUSED = 100;

    /** "Object Not Found". */
    private const NOT_FOUND = 101;

    public const PAGE_SIZE = 100;

    private const RATE_LIMIT_PER_SECOND = 1;

    public const RATE_LIMIT_PER_HOUR = 180;

    /** ComicVine counts its quota per resource over an hour. */
    public const BUDGET_WINDOW_SECONDS = 3600;

    public const HOURLY_BUDGET = 'comicvine-api-hour';

    /** "Rate limit exceeded": the hour's quota is gone at ComicVine's end. */
    private const RATE_LIMITED = 107;

    /** @var array<string, array<array-key, mixed>> Responses shared by the parts of a single page. */
    private array $local = [];

    /** @var array<string, string> Keep only the latest issue and volume when a worker visits many series. */
    private array $latest = [];

    public private(set) int $requests = 0;

    public function __construct(
        private readonly ProviderCacheContext $cacheContext,
        private readonly ProviderHealth $health,
    ) {}

    /**
     * Cached GET request. TTL in seconds; keys are derived from the path +
     * query so the same request within the TTL never hits ComicVine twice.
     *
     * @param  array<string, string|int>  $query
     * @param  bool  $requireResults  when true, an empty `results` (a transient
     *                                hiccup) is NOT cached, so the next request
     *                                self-heals, and a not-found is kept only
     *                                for the short not-found window.
     * @param  (Closure(array<array-key, mixed>): void)|null  $onFetched
     * @return array<array-key, mixed> the response's `results` member
     */
    public function get(string $path, array $query, int $ttl, bool $requireResults = false, ?Closure $onFetched = null): array
    {
        $key = $this->cacheKey(ComicVineProvider::CODE, $path, $query);
        if (isset($this->local[$key]) && ! $this->cacheContext->bypasses($key)) {
            return $this->local[$key];
        }
        $asked = false;

        $answer = $this->cached(
            $key,
            $ttl,
            function () use ($path, $query, &$asked): ?array {
                $asked = true;

                return $this->fetch($path, $query);
            },
            $requireResults ? fn (mixed $data): bool => $data === [] || $data === null : null,
        );

        // "Not found" is an answer, not a hiccup: remembered briefly, so a
        // vanished volume does not spend the hourly budget on every refresh.
        if ($answer === null && $requireResults && $asked) {
            $this->storeCached($key, null, config()->integer('tracker.comicvine.cache.not_found'));
        }

        $data = Payload::map($answer);
        if ($asked && $onFetched !== null) {
            $onFetched($data);
        }
        // A slow second request can outlive the first response's shared TTL.
        $resource = explode('/', ltrim($path, '/'), 2)[0];
        if (in_array($resource, ['issue', 'volume', 'character'], true)) {
            if (isset($this->latest[$resource])) {
                unset($this->local[$this->latest[$resource]]);
            }
            $this->latest[$resource] = $key;
        }
        if (($this->latest[$resource] ?? null) === $key || ($path === '/issues/' && ($ttl <= 0 || Cache::getStore() instanceof NullStore))) {
            unset($this->local[$key]);
            if ($data !== []) {
                $this->local[$key] = $data;
            }
        }

        return $data;
    }

    /**
     * @param  list<array<string, string|int>>  $queries
     * @return list<array<array-key, mixed>>
     */
    public function cachedPages(string $path, array $queries): array
    {
        $keys = array_map(fn (array $query): string => $this->cacheKey(ComicVineProvider::CODE, $path, $query), $queries);
        $envelopes = Cache::many($keys);
        $pages = [];
        foreach ($keys as $key) {
            $envelope = Payload::map($envelopes[$key] ?? null);
            $pages[] = $this->local[$key] ?? Payload::map($envelope[self::CACHED_ANSWER] ?? null);
        }

        return $pages;
    }

    /**
     * One request past the cache, as a probe of whether ComicVine answers and takes the key.
     *
     * @param  array<string, string|int>  $query
     */
    public function probe(string $path, array $query): void
    {
        $this->fetch($path, $query);
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<array-key, mixed>|null the `results` member; null when ComicVine reports the object not found
     */
    private function fetch(string $path, array $query): ?array
    {
        $this->guardBudget();

        $this->requests++;

        return $this->health->watch(ComicVineProvider::CODE, fn (): ?array => $this->send($path, $query));
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<array-key, mixed>|null
     */
    private function send(string $path, array $query): ?array
    {
        $base = config()->string('tracker.comicvine.base_url');
        // A character may include decades of appearances. Allow one longer
        // read instead of retrying the same large response.
        $client = match (true) {
            str_starts_with($path, '/character/') => $this->httpClient($base, ComicVineCharacters::TIMEOUT_SECONDS, 1)->withoutRedirecting(),
            $path === '/issues/', $path === '/characters/', str_starts_with($path, '/issue/'), str_starts_with($path, '/volume/') => $this->httpClient($base, retries: 1)->withoutRedirecting(),
            default => $this->httpClient($base),
        };
        $response = $this->guardConnection('ComicVine', fn () => $client
            ->get($path, [
                ...$query,
                'api_key' => $this->apiKey(),
                'format' => 'json',
            ]));

        if ($response->failed()) {
            throw $this->failure($response, 'ComicVine', $path);
        }

        // ComicVine transports errors in a 200 body: status_code 1 = OK. The
        // codes its documentation lists for a request it will never take — a
        // wrong key, a malformed URL or filter, a subscriber-only resource —
        // are refusals; the rate limit is waited out for its hour; anything
        // else may pass on its own.
        $answer = Payload::map($response->json());
        $status = Payload::int($answer, 'status_code') ?? throw ProviderException::unusableAnswer('ComicVine', $path);

        if ($status === self::NOT_FOUND) {
            return null;
        }

        if ($status === self::RATE_LIMITED) {
            throw new ProviderBusy('import.service_asked_to_wait', self::BUDGET_WINDOW_SECONDS, ['service' => 'ComicVine', 'path' => $path]);
        }

        if ($status === self::KEY_REFUSED) {
            throw new ProviderKeyRejected('tasks.provider_refuses_the_key', [
                'provider' => 'ComicVine',
                'path' => $path,
                'status' => $status,
                ...(($error = Payload::string($answer, 'error')) === null ? [] : ['reason' => $error]),
            ]);
        }

        if (in_array($status, self::REFUSALS, true)) {
            throw new ProviderRejected('import.service_answered_to', ['service' => 'ComicVine', 'status' => $status, 'path' => $path]);
        }

        if ($status !== 1) {
            throw new ProviderException('import.service_answered_try_later', ['service' => 'ComicVine', 'status' => $status, 'path' => $path]);
        }

        return Payload::map($answer['results'] ?? null);
    }

    /**
     * Cover URL out of a ComicVine image object: scale_large (`super_url`)
     * fits the 2:3 cards, then the medium scale; the original can be
     * print-resolution huge, so it is the last resort.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function coverUrl(array $data): ?string
    {
        $image = Payload::map($data['image'] ?? null);

        return Payload::webAddress($image, 'super_url') ?? Payload::webAddress($image, 'medium_url') ?? Payload::webAddress($image, 'original_url');
    }

    /** @param  array<array-key, mixed>  $row */
    public static function credit(array $row): ?IssueCredit
    {
        $name = Payload::string($row, 'name');

        $id = Payload::positiveInt($row, 'id');

        return $name === null ? null : new IssueCredit($name, $id === null ? null : (string) $id, Payload::webAddress($row, 'site_detail_url'));
    }

    private function apiKey(): string
    {
        return $this->credential('tracker.comicvine.api_key', self::KEY_VARIABLE);
    }

    private function guardBudget(): void
    {
        // The hourly budget fails fast: waiting out an exhausted hour inside
        // a web request is never acceptable, and search degrades gracefully.
        $this->throttle('ComicVine', self::HOURLY_BUDGET, self::RATE_LIMIT_PER_HOUR, self::BUDGET_WINDOW_SECONDS, maxWaitSeconds: 0.0);

        // Velocity pacing spreads bursts across seconds.
        $this->throttle('ComicVine', 'comicvine-api', self::RATE_LIMIT_PER_SECOND, 1);
    }
}
