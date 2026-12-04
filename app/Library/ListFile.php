<?php

namespace App\Library;

use App\Catalog\Creators\CreatorKind;
use App\Catalog\EpisodeCode;
use App\Catalog\Hierarchy;
use App\Catalog\ItemMetadata;
use App\Models\ListItem;
use App\Models\MediaItem;
use App\Support\CsvWriter;

/**
 * A list as a file, written a position at a time so a list of thousands never
 * sits in memory whole. Text says each position as a reader would ("Title
 * (year)", an episode or a season under its show, a person or a company by
 * name alone); the spreadsheet adds the ids it is known by. A position reads
 * its show and season off the hierarchy loaded with it
 * ({@see ListPositionCards::RELATIONS}).
 */
final readonly class ListFile
{
    /** Opens the spreadsheet so it reads the accents as UTF-8. */
    private const BYTE_ORDER_MARK = "\u{FEFF}";

    private const CSV_COLUMNS = ['title', 'year', 'type', 'provider', 'ref', 'imdb_id', 'id'];

    /** Characters no file system takes in a name, and the control ones. */
    private const UNSAFE_IN_FILE_NAMES = '/[\\\\\/:*?"<>|\x00-\x1f]/u';

    public function __construct(private string $locale) {}

    /**
     * What opens the file, before any position.
     *
     * @param  resource  $out
     */
    public function header($out, ListFileFormat $format): void
    {
        if ($format === ListFileFormat::Csv) {
            fwrite($out, self::BYTE_ORDER_MARK);
            CsvWriter::row($out, self::CSV_COLUMNS);
        }
    }

    /**
     * The position's line; nothing for a position whose target is gone.
     *
     * @param  resource  $out
     */
    public function line($out, ListFileFormat $format, ListItem $item): void
    {
        $row = $this->row($item);

        if ($row === null) {
            return;
        }

        if ($format === ListFileFormat::Csv) {
            CsvWriter::row($out, $row);

            return;
        }

        [$name, $year] = $row;
        fwrite($out, ($year === null ? $name : "{$name} ({$year})")."\n");
    }

    /** The list's title as a file name, without what a file name cannot hold; `$fallback` when nothing is left. */
    public static function fileName(string $title, ListFileFormat $format, string $fallback): string
    {
        $name = ltrim(trim((string) preg_replace(self::UNSAFE_IN_FILE_NAMES, '', $title)), '.');

        return ($name === '' ? $fallback : $name).'.'.$format->value;
    }

    /** @return list<string|int|null>|null the spreadsheet's columns, name and year first */
    private function row(ListItem $item): ?array
    {
        if ($item->person !== null) {
            return [$item->person->name, null, CreatorKind::PERSON_CARD, $item->person->provider, $item->person->provider_ref, null, null];
        }

        if ($item->company !== null) {
            return [$item->company->name, null, CreatorKind::COMPANY_CARD, $item->company->provider, $item->company->provider_ref, null, null];
        }

        $media = $item->mediaItem;

        if ($media === null) {
            return null;
        }

        return [$this->nameOf($media), $media->year, $media->type, $media->provider, $media->provider_ref, ItemMetadata::fromStored($media->metadata)->imdbId(), $media->id];
    }

    /** An episode or a season under its show ("Show – S02E05 – Title"), anything else by its own title. */
    private function nameOf(MediaItem $media): string
    {
        $parent = $media->parent;

        if ($parent === null) {
            return $media->titleIn($this->locale);
        }

        // Under a season, the show is a level higher and the episode has a code.
        $season = $parent->parent_id === null ? null : Hierarchy::seasonNumber($parent);
        $show = $parent->parent ?? $parent;
        $code = $season !== null && $media->number !== null ? EpisodeCode::of($season, $media->number) : null;

        return implode(' – ', array_filter([$show->titleIn($this->locale), $code, $media->titleIn($this->locale)], fn (?string $part): bool => $part !== null));
    }
}
