<?php

namespace App\Catalog\Providers\ComicVine;

use App\Catalog\Data\ComicCharacter;
use App\Catalog\Data\IssueCredit;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\MediaSummary;
use App\Catalog\ItemNotFoundException;
use App\Catalog\ProviderCalls;
use App\Catalog\ProviderException;
use App\Support\Payload;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Support\Facades\Cache;

final readonly class ComicVineCharacters
{
    public const TIMEOUT_SECONDS = 55;

    public const PAGE_SIZE = 20;

    private const FIELDS = 'id,name,real_name,aliases,deck,description,image,site_detail_url,birth,origin,gender,publisher,creators,powers,first_appeared_in_issue,count_of_issue_appearances,issue_credits,volume_credits,issues_died_in,team_credits,teams,character_friends,character_enemies,movies,associated_images,videos,story_arc_credits';

    public function __construct(private ComicVineClient $client, private ComicVineIssues $issues, private ComicVinePortraits $portraits) {}

    public function details(string $ref, int $page): ComicCharacter
    {
        if (! preg_match('/^[1-9][0-9]*$/D', $ref)) {
            throw ItemNotFoundException::at('ComicVine', $ref);
        }

        $row = $this->client->get('/character/4005-'.$ref.'/', ['field_list' => self::FIELDS], config()->integer('tracker.comicvine.cache.details'), requireResults: true);
        if ($row === []) {
            throw ItemNotFoundException::at('ComicVine', $ref);
        }
        $name = Payload::string($row, 'name');
        if ($name === null || Payload::id($row['id'] ?? null) !== $ref) {
            throw ProviderException::unusableAnswer('ComicVine', '/character/');
        }

        $article = ComicVineDescription::article(Payload::string($row, 'description'));
        $this->portraits->remember($row);
        $site = Payload::webAddress($row, 'site_detail_url');
        $range = self::range($row, $page);

        return new ComicCharacter(
            ref: $ref,
            name: $name,
            realName: Payload::string($row, 'real_name'),
            portrait: ComicVineClient::coverUrl($row),
            summary: Payload::string($row, 'deck'),
            publisher: Payload::string(Payload::map($row['publisher'] ?? null), 'name'),
            origin: Payload::string(Payload::map($row['origin'] ?? null), 'name'),
            birth: Payload::string($row, 'birth'),
            aliases: array_values(array_unique(preg_split('/\s*\R\s*/u', Payload::text($row, 'aliases'), -1, PREG_SPLIT_NO_EMPTY) ?: [])),
            creators: Payload::names($row['creators'] ?? null),
            powers: Payload::names($row['powers'] ?? null),
            sections: $article['sections'],
            photos: $article['photos'],
            illustrations: $article['illustrations'],
            debut: self::appearance(Payload::map($row['first_appeared_in_issue'] ?? null)),
            series: Payload::listOf($row['volume_credits'] ?? null, ComicVineClient::credit(...)),
            appearances: Payload::listOf($range['visible'], self::appearance(...)),
            page: $range['page'],
            pages: $range['pages'],
            total: $range['total'],
            friends: self::connections($row['character_friends'] ?? null),
            enemies: self::connections($row['character_enemies'] ?? null),
            teams: Payload::names($row['teams'] ?? null),
            movies: Payload::names($row['movies'] ?? null),
            arcs: Payload::names($row['story_arc_credits'] ?? null),
            externalLinks: $site === null ? [] : [ComicVineProvider::CODE => $site],
        );
    }

    public function canDeferCards(): bool
    {
        $store = Cache::getStore();

        return config()->integer('tracker.comicvine.cache.details') > 0 && ! $store instanceof NullStore && ! $store instanceof ArrayStore;
    }

    /** @return array<string, MediaSummary> */
    public function cards(string $ref, int $page): array
    {
        // The profile can expire before the deferred visit. Keep the issue
        // links in that case, never fetch a second profile to fill the grid.
        $row = $this->client->cachedPages('/character/4005-'.$ref.'/', [['field_list' => self::FIELDS]])[0] ?? [];
        if (Payload::id($row['id'] ?? null) !== $ref) {
            return [];
        }

        ['visible' => $visible, 'ids' => $ids] = self::range($row, $page);
        if ($ids === []) {
            return [];
        }

        $rows = (new ProviderCalls)->attempt(fn () => $this->client->get('/issues/', [
            'filter' => 'id:'.implode('|', $ids),
            'field_list' => 'id,name,issue_number,volume,image,cover_date,store_date',
            'limit' => ComicVineClient::PAGE_SIZE,
        ], config()->integer('tracker.comicvine.cache.details'), requireResults: true), []);

        $cards = [];
        foreach (Payload::list($rows) as $row) {
            $id = Payload::positiveInt($row, 'id');
            $parent = Payload::map($row['volume'] ?? null);
            $series = Payload::positiveInt($parent, 'id');
            $number = Payload::id($row['issue_number'] ?? null);
            if ($id === null || ! isset($visible[$id]) || $series === null || $number === null) {
                continue;
            }

            $title = Payload::string($parent, 'name') ?? Payload::string($row, 'name') ?? Payload::string($visible[$id], 'name') ?? IssueEntry::numberedTitle($number);
            $entry = new IssueEntry((string) $id, $number, $title, 0);
            $cards['issue:'.$id] = $this->issues->appearanceCard((string) $series, $entry, $row);
        }

        return $cards;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array{page: int, pages: int, total: int, visible: array<int, array<array-key, mixed>>, ids: list<int>}
     */
    private static function range(array $row, int $page): array
    {
        $credits = $row['issue_credits'] ?? null;
        // The same issue can occur twice. The reported count includes both.
        $issues = [];
        foreach (Payload::list($credits) as $row) {
            $id = Payload::positiveInt($row, 'id');
            if ($id !== null) {
                $issues[$id] ??= $row;
            }
        }

        $total = count($issues);
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($pages, max(1, $page));
        $start = ($page - 1) * self::PAGE_SIZE;
        $batch = intdiv($start, ComicVineClient::PAGE_SIZE) * ComicVineClient::PAGE_SIZE;
        $visible = array_slice($issues, $start, self::PAGE_SIZE, true);
        $ids = array_keys(array_slice($issues, $batch, ComicVineClient::PAGE_SIZE, true));

        return compact('page', 'pages', 'total', 'visible', 'ids');
    }

    /** @param array<array-key, mixed> $row */
    private static function appearance(array $row): ?IssueCredit
    {
        $id = Payload::positiveInt($row, 'id');
        if ($id === null) {
            return null;
        }
        // Only a debut usually supplies the printed number. The catalog id
        // is never a substitute for it.
        $number = Payload::id($row['issue_number'] ?? null);
        $name = Payload::text($row, 'name');

        return new IssueCredit(trim($name.($number === null ? '' : ' #'.$number)), (string) $id, null);
    }

    /** @return list<IssueCredit> */
    private static function connections(mixed $rows): array
    {
        return Payload::listOf($rows, static function (array $row): ?IssueCredit {
            $name = Payload::string($row, 'name');
            $id = Payload::positiveInt($row, 'id');

            return $name === null || $id === null ? null : new IssueCredit($name, (string) $id, null);
        });
    }
}
