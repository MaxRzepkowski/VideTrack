<?php

namespace App\Integrations\Trakt;

use App\Catalog\Creators\CreatorKind;
use App\Catalog\MediaKind;
use App\Catalog\Providers\Tmdb\TmdbProvider;
use App\Integrations\Import\Contracts\ExplainsSetup;
use App\Integrations\Import\Contracts\ReadsFile;
use App\Integrations\Import\Data\ImportInput;
use App\Integrations\Import\Data\ImportListEntry;
use App\Integrations\Import\Data\ImportListRef;
use App\Integrations\Import\Data\ImportManifest;
use App\Integrations\Import\Data\ImportMark;
use App\Integrations\Import\Data\ImportPlay;
use App\Integrations\Import\Data\ImportRating;
use App\Integrations\Import\Data\ImportSelection;
use App\Integrations\Import\Data\ManifestCategory;
use App\Integrations\Import\Data\ManifestList;
use App\Integrations\Import\Data\MediaSubject;
use App\Integrations\Import\Data\SetupNote;
use App\Integrations\Import\ImportCategory;
use App\Integrations\Import\Rows\ListRow;
use App\Integrations\Import\Rows\MediaRow;
use App\Integrations\Import\Rows\PersonListRow;
use App\Integrations\Import\Rows\SkipRow;
use App\Support\Numbers;
use App\Support\Payload;
use Carbon\CarbonImmutable;
use Generator;

/**
 * A Trakt.tv export (a ZIP of JSON files, {@see TraktArchive}). The user picks
 * which categories to bring over and which custom lists.
 *
 * Trakt keys items by a bag of external ids. With `ids.tmdb` the title is
 * placed directly (a season or an episode below its show, by number). An
 * entry whose bag misses tmdb is not lost: its other ids go to the import's
 * resolver, and only an entry nobody can place is skipped and tallied.
 */
final class TraktZipSource implements ExplainsSetup, ReadsFile
{
    public const CODE = 'trakt';

    private const SECONDS_PER_DAY = 86_400;

    public function code(): string
    {
        return self::CODE;
    }

    public function label(): string
    {
        return __('import.trakt_tv_export_zip');
    }

    public function description(): string
    {
        return __('import.choose_what_to_bring_over_below');
    }

    public function taskLabel(): string
    {
        return __('import.import_from_trakt_tv');
    }

    public function accept(): string
    {
        return '.zip';
    }

    public function notes(): array
    {
        return [
            new SetupNote(__('import.get_your_export_from_trakt_tv'), 'https://trakt.tv/settings/data'),
            new SetupNote(__('import.click_export_now_there_then_upload')),
        ];
    }

    public function analyze(ImportInput $input): ImportManifest
    {
        $archive = $this->archive($input);

        if (! $archive->isValid()) {
            return ImportManifest::invalid(__('import.this_file_is_not_a_trakt'));
        }

        if ($archive->isTooLarge()) {
            return ImportManifest::invalid(__('import.a_file_in_this_export_is'));
        }

        $categories = array_map(fn (ImportCategory $category): ManifestCategory => $category->counted($archive->count($category)), ImportCategory::cases());

        return ImportManifest::selectable($categories, array_map(
            fn (array $list) => new ManifestList((string) $list['trakt_id'], $list['name'], $list['item_count'], $list['is_public']),
            $archive->lists(),
        ));
    }

    public function rows(ImportInput $input, ImportSelection $selection): Generator
    {
        $archive = $this->archive($input);

        if ($selection->has(ImportCategory::History->value)) {
            yield from $this->history($archive);
        }

        if ($selection->has(ImportCategory::Ratings->value)) {
            yield from $this->ratings($archive);
        }

        if ($selection->has(ImportCategory::Watchlist->value)) {
            foreach ($archive->category(ImportCategory::Watchlist) as $entry) {
                yield $this->media($entry, fn (MediaSubject $subject) => new MediaRow(
                    $subject,
                    watchlist: new ImportMark(Payload::instant($entry['listed_at'] ?? null)),
                ));
            }
        }

        if ($selection->has(ImportCategory::Favorites->value)) {
            foreach ($archive->category(ImportCategory::Favorites) as $entry) {
                yield $this->media($entry, fn (MediaSubject $subject) => new MediaRow(
                    $subject,
                    favorite: new ImportMark(Payload::instant($entry['listed_at'] ?? null)),
                ));
            }
        }

        foreach ($selection->listIds as $id) {
            yield from $this->list($archive, (int) $id);
        }
    }

    private function archive(ImportInput $input): TraktArchive
    {
        return new TraktArchive($input->filePath());
    }

    /**
     * @return Generator<int, MediaRow|SkipRow>
     */
    private function history(TraktArchive $archive): Generator
    {
        foreach ($archive->category(ImportCategory::History) as $entry) {
            // History carries movie and episode watch events; only those are
            // playable positions.
            if (! in_array(Payload::enum($entry, 'type', MediaKind::class), [MediaKind::Movie, MediaKind::Episode], true)) {
                yield new SkipRow('import.skip_trakt_not_a_viewing', ['label' => $this->entryLabel($entry)]);

                continue;
            }

            $watchedAt = Payload::instant($entry['watched_at'] ?? null);

            if ($watchedAt === null) {
                yield new SkipRow('import.skip_no_watched_at', ['label' => $this->entryLabel($entry)]);

                continue;
            }

            yield $this->media($entry, fn (MediaSubject $subject) => new MediaRow(
                $subject,
                plays: [new ImportPlay(self::known($watchedAt))],
            ));
        }
    }

    /**
     * The moment of a viewing as Trakt tells it: one nobody dated stands at
     * the Unix epoch, whatever clock has carried it since.
     */
    public static function known(CarbonImmutable $watchedAt): ?CarbonImmutable
    {
        return abs($watchedAt->getTimestamp()) < self::SECONDS_PER_DAY ? null : $watchedAt;
    }

    /**
     * @return Generator<int, MediaRow|SkipRow>
     */
    private function ratings(TraktArchive $archive): Generator
    {
        foreach ($archive->category(ImportCategory::Ratings) as $entry) {
            $rating = Payload::int($entry, 'rating');

            if ($rating === null) {
                yield new SkipRow('import.skip_trakt_no_rating', ['label' => $this->entryLabel($entry)]);

                continue;
            }

            yield $this->media($entry, fn (MediaSubject $subject) => new MediaRow(
                $subject,
                rating: new ImportRating($rating, Payload::instant($entry['rated_at'] ?? null)),
            ));
        }
    }

    /**
     * @return Generator<int, ListRow|PersonListRow|MediaRow|SkipRow>
     */
    private function list(TraktArchive $archive, int $id): Generator
    {
        $meta = $archive->listMeta($id);

        if ($meta === null) {
            return;
        }

        $list = new ImportListRef($meta['name'], isPublic: $meta['is_public']);

        yield new ListRow($list);

        // Trakt sorts list items by `rank`; restore that order so the
        // imported list reads the same way it did on Trakt.
        $items = iterator_to_array($archive->listItems($id), false);
        usort($items, fn (array $a, array $b) => (Payload::int($a, 'rank') ?? 0) <=> (Payload::int($b, 'rank') ?? 0));

        foreach ($items as $entry) {
            $addedAt = Payload::instant($entry['listed_at'] ?? null);

            if (Payload::enum($entry, 'type', CreatorKind::class) === CreatorKind::Person) {
                $person = Payload::map($entry['person'] ?? null);
                $ref = $this->tmdbId($person);
                $name = Payload::string($person, 'name');

                yield $ref !== null && $name !== null
                    ? new PersonListRow($list, TmdbProvider::CODE, $ref, $name, $addedAt)
                    : SkipRow::unrecognized('import.skip_trakt_person_incomplete', ['label' => $this->entryLabel($entry)]);

                continue;
            }

            yield $this->media($entry, fn (MediaSubject $subject) => new MediaRow(
                $subject,
                lists: [new ImportListEntry($list, $addedAt)],
            ));
        }
    }

    /**
     * A Trakt entry placed at TMDB, handed to $build; a skip when no id in
     * its bag leads anywhere — or names no type at all.
     *
     * @param  array<array-key, mixed>  $entry
     * @param  callable(MediaSubject): MediaRow  $build
     */
    private function media(array $entry, callable $build): MediaRow|SkipRow
    {
        $label = $this->entryLabel($entry);

        // An entry without a type is not a position; the report still says it was there.
        if (Payload::string($entry, 'type') === null) {
            return SkipRow::unrecognized('import.skip_trakt_entry_without_type', ['label' => $label]);
        }

        $kind = Payload::enum($entry, 'type', MediaKind::class);
        $subject = $kind === null ? null : $this->subject($kind, $entry, $label);

        return $subject === null
            ? SkipRow::unrecognized('import.skip_no_id_to_look_up', ['label' => $label])
            : $build($subject);
    }

    /**
     * Which title an entry is about. With the TMDB id of the movie or show it
     * hangs off, the title is placed directly — a season or an episode below
     * its show, numbered. Trakt does not promise `ids.tmdb`; without it the
     * other ids (imdb, tvdb) go to the import's resolver like every source's.
     *
     * @param  array<array-key, mixed>  $entry
     */
    private function subject(MediaKind $kind, array $entry, string $label): ?MediaSubject
    {
        $root = in_array($kind, [MediaKind::Season, MediaKind::Episode], true) ? MediaKind::Show : $kind;
        $object = Payload::map($entry[$root->value] ?? null);
        $position = Payload::map($entry[$kind->value] ?? null);
        $numbers = match ($kind) {
            MediaKind::Season => [Payload::int($position, 'number')],
            MediaKind::Episode => [Payload::int($position, 'season'), Payload::int($position, 'number')],
            MediaKind::Movie, MediaKind::Show => [],
            default => null,
        };

        if ($numbers === null || in_array(null, $numbers, true)) {
            return null;
        }

        $path = Numbers::ints($numbers);
        $tmdb = $this->tmdbId($object);

        if ($tmdb !== null) {
            return $path === []
                ? MediaSubject::direct($kind->value, TmdbProvider::CODE, $tmdb, $label)
                : MediaSubject::below(MediaKind::Show->value, TmdbProvider::CODE, $tmdb, $path, $label);
        }

        $ids = $this->ids($object);

        if ($ids === []) {
            return null;
        }

        return $path === []
            ? MediaSubject::external($kind, $ids, $label)
            : MediaSubject::external($kind, [], $label, $ids, $path[0], $path[1] ?? null);
    }

    /**
     * Every id in an object's bag, as strings.
     *
     * @param  array<array-key, mixed>  $object
     * @return array<string, string>
     */
    private function ids(array $object): array
    {
        return Payload::ids($object['ids'] ?? null);
    }

    /** @param  array<array-key, mixed>  $object */
    private function tmdbId(array $object): ?string
    {
        return $this->ids($object)['tmdb'] ?? null;
    }

    /**
     * A human label for skip messages: the entry's title/year when present.
     *
     * @param  array<array-key, mixed>  $entry
     */
    private function entryLabel(array $entry): string
    {
        foreach (['movie', 'show', 'episode', 'season', 'person'] as $key) {
            $title = Payload::string(Payload::map($entry[$key] ?? null), 'title');

            if ($title !== null) {
                return $title;
            }
        }

        return __('import.untitled_entry');
    }
}
