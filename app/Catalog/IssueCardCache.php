<?php

namespace App\Catalog;

use App\Catalog\Data\IssuePublication;
use App\Support\Payload;
use Illuminate\Cache\NullStore;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Reading a gallery or an issue can change the next available part. Keep
 * only the dates and art together by series, so a shelf needs one cache
 * read and no provider requests. Each fetched answer expires on its own.
 */
#[Scoped]
final class IssueCardCache
{
    private const LOCK_SECONDS = 3;

    /** @var array<string, array<string, array<string, array<array-key, mixed>>>> */
    private array $local = [];

    /** @param array<string, IssuePublication> $issues Full issue refs from the fetched page. */
    public function listing(string $provider, string $series, array $issues, int $ttl): void
    {
        $this->remember($this->key($provider, $series), 'listing', $issues, $ttl);
    }

    public function detail(string $provider, string $series, string $ref, IssuePublication $issue, int $ttl): void
    {
        $this->remember($this->key($provider, $series), 'detail', [$ref => $issue], $ttl);
    }

    /** @return array<string, IssuePublication> By full issue ref. */
    public function known(string $provider, string $series): array
    {
        return $this->many([[$provider, $series]])[0];
    }

    /**
     * @param  array<int, array{string, string}>  $series  Provider and series ref by local id.
     * @return array<int, array<string, IssuePublication>>
     */
    public function many(array $series): array
    {
        $keys = array_map(fn (array $item): string => $this->key(...$item), $series);
        $values = $keys === [] ? [] : Cache::many(array_values($keys));
        $now = now()->getTimestamp();
        $cards = [];
        foreach ($keys as $id => $key) {
            $cards[$id] = [];
            $data = $this->unexpired(Payload::map($values[$key] ?? null));
            // A page kept locally during lock contention must not hide a
            // different page or a newer correction from another request.
            foreach ($this->local[$key] ?? [] as $ref => $sources) {
                foreach ($sources as $source => $fields) {
                    $at = $this->fetchedAt($fields);
                    $expires = Payload::int($fields, 'expires') ?? $at;
                    // A zero TTL retains a page for this request only.
                    if (($expires > $at && $expires <= $now) || $at < $this->fetchedAt($data[$ref][$source] ?? [])) {
                        unset($this->local[$key][$ref][$source]);

                        continue;
                    }
                    $data[$ref][$source] = $fields;
                }
            }
            foreach ($data as $ref => $sources) {
                $detail = $sources['detail'] ?? [];
                $listing = $sources['listing'] ?? [];
                // Either endpoint can correct the other. Details settle a tie,
                // and a missing field still falls back to the other response.
                $listingNewer = $this->fetchedAt($listing) > $this->fetchedAt($detail);
                $cards[$id][$ref] = IssuePublication::fromCache($listingNewer ? $listing : $detail)
                    ->withFallback(IssuePublication::fromCache($listingNewer ? $detail : $listing));
            }
        }

        return $cards;
    }

    /** @param array<string, IssuePublication> $issues */
    private function remember(string $key, string $source, array $issues, int $ttl): void
    {
        if ($issues === []) {
            return;
        }
        $fetchedAt = now()->getTimestamp();
        $rows = array_map(fn (IssuePublication $issue): array => [
            'fetchedAt' => $fetchedAt, 'expires' => $fetchedAt + $ttl, ...get_object_vars($issue),
        ], $issues);
        if ($ttl > 0 && ! (Cache::getStore() instanceof NullStore)) {
            try {
                Cache::lock($key.':lock', self::LOCK_SECONDS)->block(self::LOCK_SECONDS, function () use ($key, $source, $rows, $ttl): void {
                    $data = $this->unexpired(Cache::array($key, []));
                    foreach ($rows as $ref => $fields) {
                        $data[$ref][$source] = $fields;
                    }
                    Cache::put($key, $data, $ttl);
                });

                if (! isset($this->local[$key])) {
                    return;
                }
            } catch (LockTimeoutException) {
                // A busy cache must not lose the issue being displayed.
            }
        }

        foreach ($rows as $ref => $fields) {
            $this->local[$key][$ref][$source] = $fields;
        }
    }

    /** @param array<array-key, mixed> $fields */
    private function fetchedAt(array $fields): int
    {
        return Payload::int($fields, 'fetchedAt') ?? 0;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, array<string, array<array-key, mixed>>>
     */
    private function unexpired(array $data): array
    {
        $now = now()->getTimestamp();
        $rows = [];
        foreach ($data as $ref => $answers) {
            foreach (Payload::map($answers) as $source => $answer) {
                $fields = Payload::map($answer);
                if (is_string($ref) && is_string($source) && Payload::positiveInt($fields, 'expires') > $now) {
                    $rows[$ref][$source] = $fields;
                }
            }
        }

        return $rows;
    }

    private function key(string $provider, string $ref): string
    {
        return $provider.':issue-cards:'.$ref;
    }
}
