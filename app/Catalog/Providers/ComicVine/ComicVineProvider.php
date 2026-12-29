<?php

namespace App\Catalog\Providers\ComicVine;

use App\Catalog\Contracts\MetadataProvider;
use App\Catalog\Contracts\SupportsChangeFeed;
use App\Catalog\Contracts\SupportsHealthProbe;
use App\Catalog\Contracts\SupportsIssues;
use App\Catalog\Data\ChangeReport;
use App\Catalog\Data\ComicCharacter;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\MediaDetails;
use App\Catalog\Data\MediaSummary;
use App\Catalog\ItemNotFoundException;
use App\Catalog\MatureContent;
use App\Catalog\ProviderException;
use App\Support\Payload;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * ComicVine implementation of the metadata contracts — the `comic` module.
 * A comic is a volume. Its index is part of the same answer, while
 * cover pages and individual descriptions are requested on demand.
 * ComicVine serves neither community ratings nor any popularity / trending
 * signal, so the provider stops at search + details. Covers are absolute
 * ComicVine CDN URLs (`mediaImage` passes `http…` through).
 */
class ComicVineProvider implements MetadataProvider, SupportsChangeFeed, SupportsHealthProbe, SupportsIssues
{
    public const CODE = 'comicvine';

    /** A volume that has stood at ComicVine for years (Batman, 1940): one title by id, its id alone. */
    public const PROBE_TITLE = '796';

    /** Creators a comic names. */
    private const CREATORS_KEPT = 8;

    /** ComicVine's resource-type prefix for volume detail endpoints. */
    public const VOLUME_PREFIX = '4050';

    private const VOLUME_QUERY = [
        'field_list' => 'id,name,deck,description,image,start_year,publisher,count_of_issues,people,site_detail_url,issues',
    ];

    private const ISSUE_PAGE_REQUESTS = 2;

    private const SEARCH_RESULTS = 20;

    /**
     * ComicVine does not say which zone its dates are in, so the window of
     * the list of changes reaches a day past each end: wide enough for any
     * zone, and a volume refreshed twice costs nothing.
     */
    private const CHANGES_MARGIN_DAYS = 1;

    /** @var array<array-key, mixed> The volume can expire in the shared cache while its covers load. */
    private array $currentVolume = [];

    private int $beforeIssue = 0;

    public function __construct(private readonly ComicVineClient $client, private readonly ComicVineIssues $issues, private readonly ComicVineCharacters $characters, private readonly ComicVinePortraits $portraits) {}

    public function code(): string
    {
        return self::CODE;
    }

    public function serviceName(): string
    {
        return 'ComicVine';
    }

    public function credentialVariables(): array
    {
        return [ComicVineClient::KEY_VARIABLE];
    }

    public function probe(): void
    {
        $this->client->probe('/volume/'.self::VOLUME_PREFIX.'-'.self::PROBE_TITLE.'/', ['field_list' => 'id']);
    }

    public function search(string $query, string $locale, MatureContent $mature): array
    {
        $data = $this->client->get('/search/', [
            'query' => $query,
            'resources' => 'volume',
            'limit' => self::SEARCH_RESULTS,
            'field_list' => 'id,name,deck,image,start_year,publisher,count_of_issues',
        ], $this->ttl('search'), requireResults: true);

        $summaries = [];

        foreach (Payload::rows($data) as $result) {
            if (ComicVineClient::coverUrl($result) !== null) {
                $summaries[] = $this->summary($result);
            }
        }

        return $summaries;
    }

    public function details(string $type, string $ref, string $locale, ?string $region = null): MediaDetails
    {
        if ($type === 'issue') {
            $this->beforeIssue = $this->client->requests;
            $volume = $this->issueParent($ref);
            $data = $this->volume($volume);
            $entries = ComicVineIssues::index($data);
            if ($entries === [] && (Payload::int($data, 'count_of_issues') !== 0 || ! empty($data['issues']))) {
                throw ProviderException::unusableAnswer('ComicVine', $this->volumePath($volume));
            }
            $position = array_search(explode(':', $ref)[1], array_column($entries, 'id'), true);
            if ($position === false) {
                throw ItemNotFoundException::at('ComicVine', $ref);
            }

            return $this->issues->details($volume, $entries[$position], $position + 1);
        }

        // The type registry routes only its own type here; anything else is a bug.
        if ($type !== 'comic') {
            throw new LogicException("ComicVine does not serve details for type [{$type}].");
        }

        $data = $this->volume($ref);
        $site = Payload::webAddress($data, 'site_detail_url');
        $poster = ComicVineClient::coverUrl($data);
        $description = ComicVineDescription::parse(Payload::string($data, 'description'), extractCreators: true);

        return new MediaDetails(
            summary: $this->summary($data),
            tagline: Payload::string($data, 'deck'),
            overview: $description->overview,
            externalLinks: $site === null ? [] : ['comicvine' => $site],
            extra: [
                ...$description->extra(),
                'creators' => $this->creators($data),
                'publisher' => Payload::string(Payload::map($data['publisher'] ?? null), 'name'),
                'issues' => Payload::int($data, 'count_of_issues') === 0 && ($data['issues'] ?? null) === []
                    ? 0
                    : Payload::positiveInt($data, 'count_of_issues'),
            ],
            posters: array_filter([$poster]),
        );
    }

    /** @return array<array-key, mixed> */
    private function volume(string $ref): array
    {
        // A ref from an import or a webhook may be anything; a bad one names nothing.
        if (! ctype_digit($ref)) {
            throw ItemNotFoundException::at('ComicVine', $ref);
        }

        $this->currentVolume = [];
        $data = $this->client->get($this->volumePath($ref), self::VOLUME_QUERY, $this->ttl('details'), requireResults: true);

        if (! isset($data['id'])) {
            throw ItemNotFoundException::at('ComicVine', $ref);
        }

        if (Payload::id($data['id']) !== $ref) {
            throw ProviderException::unusableAnswer('ComicVine', '/volume/');
        }

        $this->currentVolume = $data;

        return $data;
    }

    public function issueIndex(string $ref): array
    {
        return $this->issues->dated($ref, ComicVineIssues::index($this->volume($ref)));
    }

    private function volumePath(string $ref): string
    {
        return '/volume/'.self::VOLUME_PREFIX."-{$ref}/";
    }

    public function issueCards(string $ref, array $entries): array
    {
        return $this->issues->cards($ref, $entries);
    }

    public function completeIssueCards(string $ref, array $entries): array
    {
        return $this->issues->completeCards($ref, $entries, fn (): array => $this->cachedIndex($ref));
    }

    public function datedIndex(string $ref): array
    {
        return $this->issues->dated($ref, $this->cachedIndex($ref));
    }

    /** @return list<IssueEntry> */
    private function cachedIndex(string $ref): array
    {
        $volume = $this->currentVolume;
        if (Payload::id($volume['id'] ?? null) !== $ref) {
            $volume = $this->client->cachedPages($this->volumePath($ref), [self::VOLUME_QUERY])[0] ?? [];
        }

        return Payload::id($volume['id'] ?? null) === $ref
            ? ComicVineIssues::index($volume)
            : [];
    }

    public function seriesForIssue(string $id): string
    {
        return $this->issues->seriesForIssue($id);
    }

    public function character(string $ref, int $page): ComicCharacter
    {
        return $this->characters->details($ref, $page);
    }

    public function characterPortraits(array $characters, bool $justRefreshed = false): array
    {
        // A manual refresh has already spent both reads before the redirect.
        return $this->portraits->forCharacters($characters, ! $justRefreshed && $this->client->requests - $this->beforeIssue < self::ISSUE_PAGE_REQUESTS);
    }

    public function characterCards(string $ref, int $page): array
    {
        return $this->characters->cards($ref, $page);
    }

    public function canDeferCharacterCards(): bool
    {
        return $this->characters->canDeferCards();
    }

    public function issueParent(string $ref): string
    {
        if (preg_match('/^([1-9][0-9]*):[1-9][0-9]*$/D', $ref, $parts) !== 1) {
            throw ItemNotFoundException::at('ComicVine', $ref);
        }

        return $parts[1];
    }

    public function changeFeedTypes(): array
    {
        return ['comic'];
    }

    /**
     * None: neither list has been measured to name every change (a type joins
     * only once that is shown), so every volume is asked about in turn.
     */
    public function completeChangeFeedTypes(): array
    {
        return [];
    }

    /**
     * Two of ComicVine's lists, everyone's rather than ours, read page by
     * page: volumes by their date of last update (a renamed or re-described
     * volume) and issues by the date they were added (a volume's new issue,
     * which leaves the volume's own date alone, so most such volumes are
     * missing from the first list). Each page spends the
     * same hourly budget as asking about one volume: past as many pages as
     * we hold volumes, asking each is cheaper.
     */
    public function changedAmong(string $type, array $refs, CarbonImmutable $since): ChangeReport
    {
        if ($refs === []) {
            return ChangeReport::of([]);
        }

        // To the hour: a run asked again soon after reads the pages the first one was answered.
        $window = $since->subDays(self::CHANGES_MARGIN_DAYS)->utc()->format('Y-m-d H:i:s')
            .'|'.now()->startOfHour()->addDays(self::CHANGES_MARGIN_DAYS)->utc()->format('Y-m-d H:i:s');
        $wanted = array_flip($refs);
        $changed = [];
        $pages = 0;

        // path => [field the window filters on, field to read, where the volume id sits in a row]
        $lists = [
            '/volumes/' => ['date_last_updated', 'id', 'id'],
            '/issues/' => ['date_added', 'volume', 'volume.id'],
        ];

        foreach ($lists as $path => [$filter, $field, $idAt]) {
            $offset = 0;

            do {
                if (++$pages > count($refs)) {
                    return ChangeReport::unknown();
                }

                $rows = $this->client->get($path, [
                    'filter' => "{$filter}:{$window}",
                    'field_list' => $field,
                    'sort' => 'id:asc',
                    'limit' => ComicVineClient::PAGE_SIZE,
                    'offset' => $offset,
                ], $this->ttl('changes'));

                foreach ($rows as $row) {
                    $id = Payload::id(data_get($row, $idAt));

                    if ($id !== null && isset($wanted[$id])) {
                        $changed[$id] = $id;
                    }
                }

                $offset += ComicVineClient::PAGE_SIZE;
            } while (count($rows) === ComicVineClient::PAGE_SIZE);
        }

        return ChangeReport::of(array_values($changed));
    }

    /**
     * One summary out of either shape: a search result or a volume detail
     * payload (same field names).
     *
     * @param  array<array-key, mixed>  $data
     */
    private function summary(array $data): MediaSummary
    {
        $year = Payload::int($data, 'start_year') ?? 0;

        return new MediaSummary(
            type: 'comic',
            ref: Payload::id($data['id'] ?? null) ?? throw ProviderException::missingId('ComicVine'),
            provider: $this->code(),
            title: Payload::text($data, 'name'),
            year: $year > 0 ? $year : null,
            posterPath: ComicVineClient::coverUrl($data),
            // ComicVine has no full release dates on volumes and no
            // community ratings at all.
            extra: array_filter([
                'issues' => Payload::positiveInt($data, 'count_of_issues'),
                'publisher' => Payload::string(Payload::map($data['publisher'] ?? null), 'name'),
            ]),
            progressTotal: Payload::positiveInt($data, 'count_of_issues'),
        );
    }

    /**
     * Creator display names, most-credited first (ComicVine orders `people`
     * by issue count already).
     *
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    private function creators(array $data): array
    {
        $names = [];

        foreach (Payload::list($data['people'] ?? null) as $person) {
            $name = Payload::string($person, 'name');

            if ($name !== null && ! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return array_slice($names, 0, self::CREATORS_KEPT);
    }

    private function ttl(string $kind): int
    {
        return config()->integer("tracker.comicvine.cache.{$kind}");
    }
}
