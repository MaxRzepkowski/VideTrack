<?php

namespace App\Catalog\Providers\ComicVine;

use App\Catalog\Data\CharacterPortrait;
use App\Catalog\Data\IssueCredit;
use App\Catalog\ProviderCalls;
use App\Support\Payload;
use Illuminate\Support\Facades\Cache;

/** Keep small portraits reusable across issues without loading full character biographies. */
final readonly class ComicVinePortraits
{
    private const PREFIX = 'comicvine:character-portrait:';

    public function __construct(private ComicVineClient $client) {}

    /** @param  array<array-key, mixed>  $character */
    public function remember(array $character): void
    {
        $id = Payload::positiveInt($character, 'id');
        $portrait = self::portrait($character);
        if ($id !== null && ($portrait->url !== null || $portrait->appearances !== null)) {
            Cache::put(self::PREFIX.$id, (array) $portrait, config()->integer('tracker.comicvine.cache.details'));
        }
    }

    /**
     * @param  list<IssueCredit>  $characters
     * @return array<int, CharacterPortrait>
     */
    public function forCharacters(array $characters, bool $canFetch): array
    {
        $keys = [];
        foreach ($characters as $character) {
            if ($character->ref !== null) {
                $id = (int) $character->ref;
                $keys[$id] = self::PREFIX.$id;
            }
        }
        if ($keys === []) {
            return [];
        }

        $cached = Cache::many(array_values($keys));
        $portraits = [];
        $missing = [];
        foreach ($keys as $id => $key) {
            $item = $cached[$key] ?? null;
            if (is_array($item)) {
                $portraits[$id] = new CharacterPortrait(Payload::webAddress($item, 'url'), Payload::int($item, 'appearances'));

                continue;
            }
            // Older entries hold the URL alone. Keep it visible until the
            // next available batch can bring back the appearance count.
            if (is_string($item)) {
                $portraits[$id] = new CharacterPortrait($item, null);
            }
            if (count($missing) < ComicVineClient::PAGE_SIZE) {
                $missing[$id] = $key;
            }
        }
        if (! $canFetch || $missing === []) {
            return $portraits;
        }

        ksort($missing, SORT_NUMERIC);
        $ttl = config()->integer('tracker.comicvine.cache.details');
        $rows = (new ProviderCalls)->attempt(fn () => $this->client->get('/characters/', [
            'filter' => 'id:'.implode('|', array_keys($missing)),
            'field_list' => 'id,name,image,count_of_issue_appearances',
            'limit' => ComicVineClient::PAGE_SIZE,
        ], $ttl, requireResults: true), []);

        $updates = [];
        foreach (Payload::list($rows) as $row) {
            $id = Payload::positiveInt($row, 'id');
            if ($id === null || ! isset($missing[$id])) {
                continue;
            }
            $portrait = self::portrait($row);
            $portraits[$id] = new CharacterPortrait($portrait->url ?? $portraits[$id]->url ?? null, $portrait->appearances);
            $updates[$missing[$id]] = (array) $portraits[$id];
        }
        if ($updates !== [] && $ttl > 0) {
            Cache::putMany($updates, $ttl);
        }

        return $portraits;
    }

    /** @param  array<array-key, mixed>  $row */
    private static function portrait(array $row): CharacterPortrait
    {
        $image = Payload::map($row['image'] ?? null);

        $url = Payload::webAddress($image, 'small_url') ?? Payload::webAddress($image, 'medium_url')
            ?? Payload::webAddress($image, 'thumb_url') ?? ComicVineClient::coverUrl($row);
        $count = Payload::int($row, 'count_of_issue_appearances');

        return new CharacterPortrait($url, $count !== null && $count >= 0 ? $count : null);
    }
}
