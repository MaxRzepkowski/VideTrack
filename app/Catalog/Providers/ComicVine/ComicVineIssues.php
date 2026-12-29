<?php

namespace App\Catalog\Providers\ComicVine;

use App\Catalog\Data\IssueCredits;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\IssuePublication;
use App\Catalog\Data\MediaDetails;
use App\Catalog\Data\MediaSummary;
use App\Catalog\IssueCardCache;
use App\Catalog\ItemNotFoundException;
use App\Catalog\ProviderCalls;
use App\Catalog\ProviderException;
use App\Support\Payload;
use Closure;

final readonly class ComicVineIssues
{
    public function __construct(
        private ComicVineClient $client,
        private IssueCardCache $cache,
    ) {}

    /**
     * @param  array<array-key, mixed>  $volume
     * @return list<IssueEntry>
     */
    public static function index(array $volume): array
    {
        $rows = Payload::list($volume['issues'] ?? null);
        if (count($rows) !== Payload::positiveInt($volume, 'count_of_issues')) {
            return [];
        }

        $entries = [];
        foreach ($rows as $offset => $row) {
            $id = Payload::positiveInt($row, 'id');
            $number = Payload::id($row['issue_number'] ?? null);
            if ($id === null || isset($entries[$id]) || $number === null || trim($number) === '') {
                return [];
            }

            $number = trim($number);
            $entries[$id] = new IssueEntry((string) $id, $number, Payload::string($row, 'name') ?? IssueEntry::numberedTitle($number), $offset);
        }

        usort($entries, static fn (IssueEntry $left, IssueEntry $right): int => strnatcasecmp($left->number, $right->number)
            ?: $left->id <=> $right->id);

        return $entries;
    }

    /**
     * An offset is only a hint. Join on both ids even when the pages come
     * back in the same order as the volume's index.
     *
     * @param  list<IssueEntry>  $entries
     * @return list<MediaSummary>
     */
    public function cards(string $ref, array $entries): array
    {
        $rows = $this->rows($ref, $entries);

        return array_map(fn (IssueEntry $entry): MediaSummary => $this->summary($ref, $entry, $rows[$entry->id] ?? null), $entries);
    }

    /** @param array<array-key, mixed> $row */
    public function appearanceCard(string $ref, IssueEntry $entry, array $row): MediaSummary
    {
        return $this->summary($ref, $entry, $this->publication($row));
    }

    /**
     * @param  list<IssueEntry>  $entries
     * @param  Closure(): list<IssueEntry>  $index
     * @return list<MediaSummary>
     */
    public function completeCards(string $ref, array $entries, Closure $index): array
    {
        $rows = $this->rows($ref, $entries, $index);
        $cards = [];
        foreach ($entries as $position => $entry) {
            $row = $rows[$entry->id] ?? throw ProviderException::unusableAnswer('ComicVine', '/issues/');
            $cards[] = $this->summary($ref, $entry, $row, $position + 1);
        }

        return $cards;
    }

    /**
     * @param  list<IssueEntry>  $entries
     * @return array<int, array<string, string|int>> by offset
     */
    private function queries(string $ref, array $entries): array
    {
        $pages = [];
        foreach ($entries as $entry) {
            $offset = intdiv($entry->offset, ComicVineClient::PAGE_SIZE) * ComicVineClient::PAGE_SIZE;
            $pages[$offset] ??= [
                'filter' => 'volume:'.$ref,
                'field_list' => 'id,volume,image,cover_date,store_date',
                'limit' => ComicVineClient::PAGE_SIZE,
                'offset' => $offset,
            ];
        }

        return $pages;
    }

    /**
     * @param  list<IssueEntry>  $entries
     * @param  (Closure(): list<IssueEntry>)|null  $index  strict reads can consult the volume's full index
     * @return array<int, IssuePublication>
     */
    private function rows(string $ref, array $entries, ?Closure $index = null): array
    {
        $queries = $this->queries($ref, $entries);
        $calls = $index === null ? new ProviderCalls : null;
        $pending = $queries;
        if ($calls !== null && count($queries) > 1) {
            // Reading order can scatter a single screen across many offsets.
            // Fetch its ids together, keeping whole pages for bulk operations.
            $ids = array_slice(array_column($entries, 'id'), 0, ComicVineClient::PAGE_SIZE);
            $pending = [[...$queries[array_key_first($queries)], 'filter' => 'id:'.implode('|', $ids), 'offset' => 0]];
        }
        $missing = array_fill_keys(array_column($entries, 'id'), true);
        $seen = [];
        $expected = null;
        while ($pending !== []) {
            $offset = array_key_first($pending);
            $query = $pending[$offset];
            unset($pending[$offset]);
            $page = $calls === null ? $this->page($ref, $query) : $calls->attempt(fn () => $this->page($ref, $query), []);
            if ($page === []) {
                break;
            }

            $rows = $this->byId($ref, $page);
            if ($calls === null && (! array_is_list($page) || count($rows) !== count($page)
                || count($page) > ComicVineClient::PAGE_SIZE || array_intersect_key($rows, $seen) !== [])) {
                throw ProviderException::unusableAnswer('ComicVine', '/issues/');
            }
            $seen += $rows;
            $missing = array_diff_key($missing, $rows);
            if ($missing === []) {
                break;
            }
            if ($calls !== null) {
                continue;
            }

            if ($expected === null && $pending === []) {
                // The two lists can be ordered differently. Search only pages
                // of this volume, once each, and only after a credible mismatch.
                $volume = $index();
                $expected = array_fill_keys(array_column($volume, 'id'), true);
                $total = array_sum(array_map(fn (int $start) => min(ComicVineClient::PAGE_SIZE, count($expected) - $start), array_keys($queries)));
                if (count($seen) !== $total || array_diff_key($seen + $missing, $expected) !== []) {
                    throw ProviderException::unusableAnswer('ComicVine', '/issues/');
                }
                $pending = $this->remainingPages($ref, array_diff_key($this->queries($ref, $volume), $queries), $missing);
            } elseif ($expected !== null && (count($rows) !== min(ComicVineClient::PAGE_SIZE, count($expected) - $offset) || array_diff_key($rows, $expected) !== [])) {
                throw ProviderException::unusableAnswer('ComicVine', '/issues/');
            }
        }

        $known = $this->cache->known(ComicVineProvider::CODE, $ref);
        $rows = [];
        foreach ($seen as $id => $row) {
            $rows[$id] = $known[$ref.':'.$id] ?? $this->publication($row);
        }

        return $rows;
    }

    /**
     * Try a page already known to contain the missing id before spending
     * another request. The client still enforces freshness on the actual read.
     *
     * @param  array<int, array<string, string|int>>  $pending
     * @param  array<array-key, true>  $missing
     * @return array<int, array<string, string|int>>
     */
    private function remainingPages(string $ref, array $pending, array $missing): array
    {
        if (count($pending) < 2) {
            return $pending;
        }

        ksort($pending);
        $offsets = array_keys($pending);
        $known = [];
        foreach ($this->client->cachedPages('/issues/', array_values($pending)) as $i => $page) {
            if (array_intersect_key($this->byId($ref, $page), $missing) !== []) {
                $offset = $offsets[$i];
                $known[$offset] = $pending[$offset];
            }
        }

        return $known + $pending;
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<array-key, mixed>
     */
    private function page(string $ref, array $query): array
    {
        return $this->client->get('/issues/', $query, $this->ttl(), requireResults: true, onFetched: function (array $page) use ($ref): void {
            $issues = [];
            foreach ($this->byId($ref, $page) as $id => $row) {
                $issues[$ref.':'.$id] = $this->publication($row);
            }
            $this->cache->listing(ComicVineProvider::CODE, $ref, $issues, $this->ttl());
        });
    }

    /**
     * @param  array<array-key, mixed>  $results
     * @return array<int, array<array-key, mixed>>
     */
    private function byId(string $ref, array $results): array
    {
        $rows = [];
        foreach (Payload::list($results) as $row) {
            $id = Payload::positiveInt($row, 'id');
            if ($id !== null && $this->belongsTo($row, $ref)) {
                $rows[$id] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param  list<IssueEntry>  $entries
     * @return list<IssueEntry>
     */
    public function dated(string $ref, array $entries): array
    {
        if ($entries === []) {
            return [];
        }

        $known = $this->cache->known(ComicVineProvider::CODE, $ref);
        $dated = [];
        foreach ($entries as $entry) {
            $card = $known[$ref.':'.$entry->id] ?? null;
            $dated[] = $card === null ? $entry : $entry->withPublication($card);
        }

        return $dated;
    }

    public function seriesForIssue(string $id): string
    {
        if (! preg_match('/^[1-9][0-9]*$/D', $id)) {
            throw ItemNotFoundException::at('ComicVine', $id);
        }
        $row = $this->issue($id);

        return (string) (Payload::positiveInt(Payload::map($row['volume'] ?? null), 'id')
            ?? throw ProviderException::unusableAnswer('ComicVine', '/issue/'));
    }

    /** @return array<array-key, mixed> */
    private function issue(string $id, ?string $expectedSeries = null): array
    {
        // Following a link and opening its canonical page use the same cache key.
        $path = '/issue/4000-'.$id.'/';
        $row = $this->client->get($path, [
            'field_list' => 'id,volume,deck,description,image,cover_date,store_date,site_detail_url,person_credits,character_credits,story_arc_credits,team_credits,location_credits,object_credits,concept_credits,associated_images',
        ], $this->ttl(), requireResults: true, onFetched: function (array $data) use ($id, $expectedSeries): void {
            $parent = Payload::positiveInt(Payload::map($data['volume'] ?? null), 'id');
            if ($parent !== null && Payload::id($data['id'] ?? null) === $id && ($expectedSeries === null || (string) $parent === $expectedSeries)) {
                $this->cache->detail(ComicVineProvider::CODE, (string) $parent, $parent.':'.$id, $this->publication($data), $this->ttl());
            }
        });
        if ($row === []) {
            throw ItemNotFoundException::at('ComicVine', $id);
        }
        if (Payload::id($row['id'] ?? null) !== $id || ($expectedSeries !== null && ! $this->belongsTo($row, $expectedSeries))) {
            throw ProviderException::unusableAnswer('ComicVine', $path);
        }

        return $row;
    }

    public function details(string $ref, IssueEntry $entry, int $position): MediaDetails
    {
        $row = $this->issue($entry->id, $ref);
        $description = ComicVineDescription::parse(Payload::string($row, 'description'));
        $known = $this->cache->known(ComicVineProvider::CODE, $ref);
        // The raw response may come from cache and predate a corrected listing.
        $card = $known[$ref.':'.$entry->id] ?? $this->publication($row);
        $roles = [];
        foreach (Payload::list($row['person_credits'] ?? null) as $person) {
            $credit = ComicVineClient::credit($person);
            if ($credit !== null) {
                foreach (explode(',', Payload::text($person, 'role')) as $role) {
                    $roles[strtolower(trim($role)) ?: 'creator'][] = $credit;
                }
            }
        }

        $covers = $images = [];
        foreach (Payload::list($row['associated_images'] ?? null) as $image) {
            $url = Payload::webAddress($image, 'original_url');
            if ($url !== null) {
                if (str_contains(Payload::text($image, 'image_tags'), 'Covers')) {
                    $covers[] = $url;
                } else {
                    $images[] = $url;
                }
            }
        }

        $site = Payload::webAddress($row, 'site_detail_url');

        return new MediaDetails(
            summary: $this->summary($ref, $entry, $card, $position),
            overview: $description->overview ?? Payload::string($row, 'deck'),
            externalLinks: $site === null ? [] : ['comicvine' => $site],
            extra: $description->extra(),
            issueCredits: new IssueCredits(
                issueNumber: $entry->number,
                coverDate: $card->coverDate,
                saleDate: $card->saleDate,
                roles: $roles,
                characters: Payload::listOf($row['character_credits'] ?? null, ComicVineClient::credit(...)),
                arcs: Payload::listOf($row['story_arc_credits'] ?? null, ComicVineClient::credit(...)),
                teams: Payload::listOf($row['team_credits'] ?? null, ComicVineClient::credit(...)),
                locations: Payload::listOf($row['location_credits'] ?? null, ComicVineClient::credit(...)),
                objects: Payload::listOf($row['object_credits'] ?? null, ComicVineClient::credit(...)),
                concepts: Payload::listOf($row['concept_credits'] ?? null, ComicVineClient::credit(...)),
            ),
            posters: $covers,
            backdrops: $images,
        );
    }

    /** @param  array<array-key, mixed>  $row */
    private function publication(array $row): IssuePublication
    {
        return new IssuePublication(
            saleDate: Payload::calendarDate($row, 'store_date'),
            coverDate: Payload::calendarDate($row, 'cover_date'),
            posterPath: ComicVineClient::coverUrl($row),
        );
    }

    private function summary(string $ref, IssueEntry $entry, ?IssuePublication $card, ?int $position = null): MediaSummary
    {
        return new MediaSummary(
            type: 'issue',
            number: $position,
            ref: $ref.':'.$entry->id,
            provider: ComicVineProvider::CODE,
            title: $entry->title,
            year: Payload::calendarDay($card->coverDate ?? $card?->saleDate)?->year,
            posterPath: $card?->posterPath,
            releaseDate: $card?->releaseDate(),
            issueNumber: $entry->number,
            publication: $card,
            sourceId: $entry->id,
        );
    }

    /** @param  array<array-key, mixed>  $row */
    private function belongsTo(array $row, string $ref): bool
    {
        return Payload::id(Payload::map($row['volume'] ?? null)['id'] ?? null) === $ref;
    }

    private function ttl(): int
    {
        return config()->integer('tracker.comicvine.cache.details');
    }
}
