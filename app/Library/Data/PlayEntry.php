<?php

namespace App\Library\Data;

use App\Accounts\UserCalendar;
use App\Enums\PlayOutcome;
use App\Models\Play;
use JsonSerializable;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One closed attempt in a title's history, as the plays endpoint lists it and
 * the history panel edits it: completed or dropped, with the cost recorded
 * for types that count one (games: minutes, books: pages).
 */
#[TypeScript]
final readonly class PlayEntry implements JsonSerializable
{
    public function __construct(
        public int $id,
        /** Null when nobody knows when it was. */
        public ?string $watchedAt,
        public PlayOutcome $outcome,
        /** In the type's progress unit; null where none was kept. */
        public ?int $amount,
        public int $cycle,
        /** Where the entry came in from (`ui`, `api`, `import:<service>`, `scrobble:<server>`); null when that was never kept. */
        public ?string $source,
    ) {}

    public static function of(Play $play, UserCalendar $calendar): self
    {
        return new self(
            id: $play->id,
            watchedAt: $play->date_precision->shown($play->watched_at, $calendar)?->toIso8601String(),
            outcome: $play->outcome,
            amount: $play->amount,
            cycle: $play->cycleNumber(),
            source: $play->source,
        );
    }

    /**
     * @return array{
     *     id: int,
     *     watchedAt: string|null,
     *     outcome: value-of<PlayOutcome>,
     *     amount: int|null,
     *     cycle: int,
     *     source: string|null
     * }
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'watchedAt' => $this->watchedAt,
            'outcome' => $this->outcome->value,
            'amount' => $this->amount,
            'cycle' => $this->cycle,
            'source' => $this->source,
        ];
    }
}
