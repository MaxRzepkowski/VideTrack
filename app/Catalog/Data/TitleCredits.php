<?php

namespace App\Catalog\Data;

use App\Catalog\Department;

/**
 * Who is in a title and who made it, as its catalogue credits them, cut to
 * its head: the top of the billing and the crew that made it, which is what
 * the library keeps of a title.
 */
final readonly class TitleCredits
{
    /** Crew worth naming: who made it, not who catered it. */
    public const CREW_DEPARTMENTS = [Department::Directing, Department::Writing];

    /**
     * @param  list<CreditData>  $cast
     * @param  list<CreditData>  $crew
     */
    public function __construct(
        public array $cast,
        public array $crew,
    ) {}

    /**
     * The top of the billing and the crew that made it, each cut where the
     * caller has room.
     *
     * @param  list<CreditData>  $cast
     * @param  list<CreditData>  $crew
     * @param  int|null  $crewShown  null for all of it
     */
    public static function head(array $cast, array $crew, int $castShown, ?int $crewShown = null): self
    {
        usort($cast, fn (CreditData $a, CreditData $b): int => $a->order <=> $b->order);
        $core = array_values(array_filter($crew, fn (CreditData $credit): bool => in_array($credit->department, self::CREW_DEPARTMENTS, true)));

        return new self(array_slice($cast, 0, $castShown), array_slice($core, 0, $crewShown));
    }
}
