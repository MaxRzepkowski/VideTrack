<?php

namespace App\Http\Requests\Api\V1;

use App\Catalog\Data\IdQuery;
use App\Catalog\ExternalIdResolver;
use App\Catalog\ExternalIdSource;
use App\Catalog\MediaKind;
use App\Catalog\MediaRef;
use App\Catalog\MediaTypeRegistry;
use App\Support\Payload;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Titles by their ids in a catalogue, each with its media type. */
class LookupIdsRequest extends FormRequest
{
    /** Ids in one call: each may be a question to its catalogue. */
    public const MAX_IDS = 25;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $types = app(MediaTypeRegistry::class);

        return [
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_IDS],
            'ids.*.source' => ['required', Rule::in(self::sources($types))],
            'ids.*.id' => ['required', 'string', 'max:'.MediaRef::MAX_LENGTH, MediaRef::FORMAT],
            'ids.*.type' => ['required', Rule::in(self::types($types))],
        ];
    }

    /**
     * The catalogues an id may come from: the other catalogues we translate
     * from, and our own, whose id is the title's ref.
     *
     * @return list<string>
     */
    public static function sources(MediaTypeRegistry $types): array
    {
        return array_values(array_unique([
            ...array_map(fn (ExternalIdSource $source): string => $source->value, ExternalIdSource::cases()),
            ...$types->ownCatalogues(),
        ]));
    }

    /**
     * What a title found by an id can be: any type served here whose titles
     * have ids of their own.
     *
     * @return list<string>
     */
    public static function types(MediaTypeRegistry $types): array
    {
        return array_values(array_filter(array_keys($types->all()), function (string $code): bool {
            $kind = MediaKind::tryFrom($code);

            return $kind !== null && ExternalIdResolver::hasOwnIds($kind);
        }));
    }

    /**
     * @return list<IdQuery>
     */
    public function queries(): array
    {
        return array_map(fn (array $id): IdQuery => new IdQuery(
            source: Payload::text($id, 'source'),
            id: Payload::text($id, 'id'),
            kind: MediaKind::from(Payload::text($id, 'type')),
        ), Payload::list($this->validated('ids')));
    }
}
