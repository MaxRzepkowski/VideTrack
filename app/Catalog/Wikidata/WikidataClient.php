<?php

namespace App\Catalog\Wikidata;

use App\Catalog\ProviderBusy;
use App\Catalog\ProviderCacheContext;
use App\Catalog\ProviderException;
use App\Catalog\ProviderRejected;
use App\Catalog\Providers\Concerns\MakesCachedRequests;
use App\Catalog\Providers\Concerns\SendsHttpRequests;
use App\Support\Payload;
use Illuminate\Support\Facades\Cache;

/**
 * Thin, cached client for the public Wikidata SPARQL endpoint. Wikidata needs
 * no key but asks for a descriptive User-Agent; all reads go through the cache
 * so the same query within the TTL never hits the endpoint twice.
 */
class WikidataClient
{
    use MakesCachedRequests, SendsHttpRequests;

    /** Wikidata's name among the catalogs: the key its item ids go under. */
    public const CODE = 'wikidata';

    // Fail fast: a question may hold up a request (an id looked up through the
    // API), so a slow endpoint must free it quickly, and a retry would stack
    // timeouts.
    private const TIMEOUT_SECONDS = 6;

    public function __construct(private readonly ProviderCacheContext $cacheContext) {}

    /** Whether the id names a Wikidata item, and so is safe to paste into a query. */
    public static function isItem(string $qid): bool
    {
        return preg_match('/^Q\d+$/', $qid) === 1;
    }

    /**
     * Run a SPARQL query and return its bindings. The default timeout is the
     * render path's; a background job that can afford to wait says how long.
     *
     * @return list<array<array-key, mixed>>
     */
    public function select(string $sparql, int $timeoutSeconds = self::TIMEOUT_SECONDS): array
    {
        $key = $this->cacheKey(self::CODE, $sparql);
        $failed = "{$key}:failed";

        try {
            return Payload::list($this->cached($key, config()->integer('tracker.wikidata.cache.query'), function () use ($failed, $sparql, $timeoutSeconds): array {
                // A question failed a moment ago stays failed for a short while,
                // read only where no answer is kept: a slow or unreachable
                // Wikidata costs one timeout per window, not one per question,
                // and no caller reads it as an empty answer worth keeping (a
                // title's relations replaced by none).
                if (Cache::has($failed)) {
                    throw new ProviderException('tasks.provider_is_not_answering', ['provider' => 'Wikidata']);
                }

                return $this->fetch($sparql, $timeoutSeconds);
            }));
        } catch (ProviderBusy $e) {
            // A limit is no failure: the caller waits it out and asks again, and is answered.
            throw $e;
        } catch (ProviderException|ProviderRejected $e) {
            // Kept, not renewed: asked again within the window, the question fails without extending it.
            Cache::add($failed, true, config()->integer('tracker.wikidata.cache.failure'));

            throw $e;
        }
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function fetch(string $sparql, int $timeoutSeconds): array
    {
        $response = $this->guardConnection('Wikidata', fn () => $this->httpClient(
            config()->string('tracker.wikidata.base_url'),
            timeoutSeconds: $timeoutSeconds,
            retries: 0,
        )
            ->withUserAgent(config()->string('tracker.wikidata.user_agent'))
            ->get('/sparql', ['query' => $sparql, 'format' => 'json']));

        if ($response->failed()) {
            throw $this->failure($response, 'Wikidata', 'sparql');
        }

        $bindings = data_get($response->json(), 'results.bindings');

        return is_array($bindings) ? array_values(array_filter($bindings, 'is_array')) : [];
    }
}
