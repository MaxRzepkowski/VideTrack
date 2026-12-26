<?php

namespace App\Catalog\Providers\Hardcover;

use App\Catalog\Contracts\MetadataProvider;
use App\Catalog\Contracts\SupportsBulkExternalIdLookup;
use App\Catalog\Contracts\SupportsCollections;
use App\Catalog\Contracts\SupportsDiscovery;
use App\Catalog\Contracts\SupportsHealthProbe;
use App\Catalog\Contracts\SupportsIsbnLookup;
use App\Catalog\Contracts\SupportsPersonPage;
use App\Catalog\Contracts\SupportsSimilarTitles;
use App\Catalog\Contracts\SupportsSummaryLookup;
use App\Catalog\Contracts\SupportsTrending;
use App\Catalog\Data\CollectionDetails;
use App\Catalog\Data\GenreOption;
use App\Catalog\Data\MediaDetails;
use App\Catalog\Data\MediaSummary;
use App\Catalog\Data\Paginated;
use App\Catalog\Data\PersonDetails;
use App\Catalog\ExternalIdSource;
use App\Catalog\MatureContent;
use App\Support\Payload;

/**
 * Hardcover implementation of the metadata contracts — the `book` module.
 * Books are flat (no hierarchy); refs are Hardcover
 * numeric book ids. Hardcover describes a book in English; only a book's
 * page reads the locale, for the title and cover of the reader's edition.
 * Cover URLs are absolute assets-CDN URLs (`mediaImage` passes `http…`
 * through).
 *
 * The face the registry knows: search, similar books, discovery and the
 * Goodreads id lookup live here, a book's page in HardcoverBookPage, an
 * author's page in HardcoverAuthors, a series in HardcoverSeries, the reading
 * of both answer shapes in HardcoverPayload.
 */
class HardcoverProvider implements MetadataProvider, SupportsBulkExternalIdLookup, SupportsCollections, SupportsDiscovery, SupportsHealthProbe, SupportsIsbnLookup, SupportsPersonPage, SupportsSimilarTitles, SupportsSummaryLookup, SupportsTrending
{
    public const CODE = 'hardcover';

    /** Editions asked for per lookup by ISBN: all of one work lead to the same book. */
    private const EDITIONS_ASKED = 10;

    /** Books asked for a shelf: more than it shows, as those without a cover fall out. */
    private const SHELF_ROWS = 30;

    /** An upcoming book needs more readers than this: it keeps self-published datestuffing off the shelf, like IGDB's hypes filter. */
    private const UPCOMING_MIN_READERS = 10;

    /** A tag on more books than this is offered as a genre. */
    private const GENRE_MIN_BOOKS = 1000;

    private const GENRES_OFFERED = 40;

    /** A book that has stood at Hardcover for years (Dune): one title by id, its id alone. */
    public const PROBE_TITLE = 312460;

    /** Pages of one genre offered: more than anyone browses. */
    private const MAX_GENRE_PAGES = 100;

    /** Books on one page of a genre listing, and in one answer to a search. */
    private const PAGE_SIZE = 20;

    /**
     * Similar books asked for, the most similar first: more than the page's
     * shelf shows, with room for the ones that have no cover.
     */
    private const SIMILAR_ASKED = 20;

    public function __construct(
        private readonly HardcoverClient $client,
        private readonly HardcoverPayload $payload,
        private readonly HardcoverAuthors $authors,
        private readonly HardcoverSeries $series,
        private readonly HardcoverBookPage $bookPage,
        private readonly HardcoverLookups $lookups,
    ) {}

    public function code(): string
    {
        return $this->payload->code();
    }

    public function serviceName(): string
    {
        return 'Hardcover';
    }

    public function credentialVariables(): array
    {
        return [HardcoverClient::KEY_VARIABLE];
    }

    public function probe(): void
    {
        $this->client->probe('query Probe($id: Int!) { books_by_pk(id: $id) { id } }', ['id' => self::PROBE_TITLE]);
    }

    public function search(string $query, string $locale, MatureContent $mature): array
    {
        $data = $this->client->query(
            'query Search($query: String!) {
                search(query: $query, query_type: "books", per_page: '.self::PAGE_SIZE.', page: 1) { results }
            }',
            ['query' => $query],
            $this->payload->ttl('search'),
            requireKey: 'search.results.hits',
        );

        return $this->payload->documentSummaries($data);
    }

    public function bookByIsbns(array $isbns, string $locale): ?MediaSummary
    {
        $isbns = array_values(array_filter($isbns, fn (string $isbn): bool => $isbn !== ''));

        if ($isbns === []) {
            return null;
        }

        // Editions of one work all point back to the same book, so any ISBN of
        // the work lands on it — take the first edition that carries a book.
        $data = $this->client->query(
            'query ByIsbn($isbns: [String!]!) {
                editions(where: {isbn_13: {_in: $isbns}}, limit: '.self::EDITIONS_ASKED.') {
                    book { '.HardcoverPayload::SUMMARY_FIELDS.' }
                }
            }',
            ['isbns' => $isbns],
            $this->payload->ttl('details'),
        );

        foreach (Payload::list($data['editions'] ?? null) as $edition) {
            $book = Payload::map($edition['book'] ?? null);

            if (Payload::positiveInt($book, 'id') !== null) {
                return $this->payload->summary($book);
            }
        }

        return null;
    }

    public function details(string $type, string $ref, string $locale, ?string $region = null): MediaDetails
    {
        return $this->bookPage->details($type, $ref, $locale);
    }

    public function similarTo(string $type, string $ref, string $locale): array
    {
        // The ids come with the book's answer, which the page has just fetched
        // and the cache still holds; only the cards cost a request of their own.
        return $this->cardsInOrder(array_slice($this->bookPage->similarIds($type, $ref), 0, self::SIMILAR_ASKED), $this->payload->ttl('similar'));
    }

    public function externalIdSources(): array
    {
        return [ExternalIdSource::Goodreads];
    }

    public function refForExternalId(string $type, ExternalIdSource $source, string $id): ?string
    {
        return $this->refsForExternalIds($type, $source, [$id])[$id] ?? null;
    }

    public function refsForExternalIds(string $type, ExternalIdSource $source, array $ids): array
    {
        return $type === 'book' && $source === ExternalIdSource::Goodreads && $ids !== [] ? $this->lookups->byGoodreads($ids) : [];
    }

    public function summaries(string $type, array $refs, string $locale): array
    {
        return $type === 'book' && $refs !== [] ? $this->lookups->summaries($refs, $locale) : [];
    }

    public function collection(string $ref, string $locale): CollectionDetails
    {
        return $this->series->collection($ref);
    }

    public function person(string $ref, string $locale, MatureContent $mature): PersonDetails
    {
        return $this->authors->person($ref, $locale);
    }

    public function trending(string $locale): array
    {
        // books_trending only serves ids ranked by recent reader activity;
        // a second query fills the summaries.
        $data = $this->client->query(
            'query Trending($from: date!, $to: date!) {
                books_trending(from: $from, to: $to, limit: '.self::SHELF_ROWS.') { ids }
            }',
            ['from' => today()->subMonth()->toDateString(), 'to' => today()->toDateString()],
            $this->payload->ttl('listing'),
            requireKey: 'books_trending.ids',
        );

        $cards = $this->cardsInOrder($this->payload->bookIds(data_get($data, 'books_trending.ids')), $this->payload->ttl('listing'));

        return array_slice($cards, 0, HardcoverPayload::SHELF_SIZE);
    }

    public function discoverableTypes(): array
    {
        return ['book'];
    }

    public function popular(string $type, string $locale, MatureContent $mature): array
    {
        $this->payload->assertBook($type);

        $data = $this->client->query(
            'query Popular {
                books(order_by: {users_count: desc_nulls_last}, limit: '.self::SHELF_ROWS.') { '.HardcoverPayload::SUMMARY_FIELDS.' }
            }',
            [],
            $this->payload->ttl('listing'),
            requireKey: 'books',
        );

        return $this->payload->bookSummaries($data);
    }

    public function upcoming(string $type, string $locale, MatureContent $mature): array
    {
        $this->payload->assertBook($type);

        $data = $this->client->query(
            'query Upcoming($today: date!) {
                books(
                    where: {release_date: {_gte: $today}, users_count: {_gt: '.self::UPCOMING_MIN_READERS.'}},
                    order_by: {release_date: asc},
                    limit: '.self::SHELF_ROWS.'
                ) { '.HardcoverPayload::SUMMARY_FIELDS.' }
            }',
            ['today' => today()->toDateString()],
            $this->payload->ttl('listing'),
            requireKey: 'books',
        );

        return $this->payload->bookSummaries($data);
    }

    public function genres(string $type, string $locale): array
    {
        $this->payload->assertBook($type);

        $data = $this->client->query(
            'query Genres {
                tags(
                    where: {tag_category: {category: {_eq: "Genre"}}, count: {_gt: '.self::GENRE_MIN_BOOKS.'}},
                    order_by: {count: desc_nulls_last},
                    limit: '.self::GENRES_OFFERED.'
                ) { tag }
            }',
            [],
            $this->payload->ttl('listing'),
            requireKey: 'tags',
        );

        $genres = [];

        foreach (Payload::list($data['tags'] ?? null) as $tag) {
            $name = Payload::string($tag, 'tag');

            if ($name !== null) {
                // The search index filters by genre NAME, so the name is the
                // ref — there is no stable numeric genre id in the index.
                $genres[] = new GenreOption($name, $name);
            }
        }

        return $genres;
    }

    public function byGenre(string $type, string $genreRef, string $locale, MatureContent $mature, int $page = 1): Paginated
    {
        $this->payload->assertBook($type);

        $page = max(1, $page);

        // Typesense filter syntax: backticks quote values with spaces or
        // punctuation; strip them from the input to avoid breaking out.
        $filter = 'genres:=`'.str_replace('`', '', $genreRef).'`';

        $data = $this->client->query(
            'query ByGenre($filter: String!, $page: Int!) {
                search(
                    query: "*", query_type: "books", per_page: '.self::PAGE_SIZE.', page: $page,
                    sort: "users_count:desc", filter_by: $filter
                ) { results }
            }',
            ['filter' => $filter, 'page' => $page],
            $this->payload->ttl('listing'),
            requireKey: 'search.results.hits',
        );

        $found = Payload::positiveInt(Payload::map(data_get($data, 'search.results')), 'found') ?? 0;

        return new Paginated(
            // A genre shelf is curated: a book without a cover would break the even grid.
            items: array_values(array_filter($this->payload->documentSummaries($data), fn (MediaSummary $book): bool => $book->posterPath !== null)),
            page: $page,
            // Typesense stops serving results deep into a listing; 100 pages
            // of one genre is more than anyone browses anyway.
            totalPages: min(self::MAX_GENRE_PAGES, max(1, (int) ceil($found / self::PAGE_SIZE))),
            total: $found,
        );
    }

    /**
     * Cards of books known only by id (a trending ranking, a similar list),
     * in the order given; a book Hardcover no longer has, or one without a
     * cover, left out of the shelf.
     *
     * @param  list<int>  $ids
     * @return list<MediaSummary>
     */
    private function cardsInOrder(array $ids, int $ttl): array
    {
        if ($ids === []) {
            return [];
        }

        $books = $this->client->query(
            'query BooksByIds($ids: [Int!]!) {
                books(where: {id: {_in: $ids}}) { '.HardcoverPayload::SUMMARY_FIELDS.' }
            }',
            ['ids' => $ids],
            $ttl,
            requireKey: 'books',
        );

        // The books query loses the order asked; restore it.
        $byId = [];

        foreach (Payload::list($books['books'] ?? null) as $book) {
            $byId[Payload::positiveInt($book, 'id') ?? 0] = $book;
        }

        $summaries = [];

        foreach ($ids as $id) {
            if (isset($byId[$id]) && $this->payload->coverUrl($byId[$id]) !== null) {
                $summaries[] = $this->payload->summary($byId[$id]);
            }
        }

        return $summaries;
    }
}
