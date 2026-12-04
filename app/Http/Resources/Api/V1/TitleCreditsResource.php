<?php

namespace App\Http\Resources\Api\V1;

use App\Catalog\Data\CreditData;
use App\Catalog\Data\TitleCredits;
use Illuminate\Http\Request;

/**
 * A title's cast and crew: each person with the `provider` and `ref` their
 * own titles are read by (`people/{provider}/{ref}/credits`), their part and
 * their character or job.
 *
 * @mixin TitleCredits
 */
class TitleCreditsResource extends ApiResource
{
    public function __construct(private readonly TitleCredits $credits)
    {
        parent::__construct($credits);
    }

    /**
     * @return array{cast: list<array{provider: string, ref: string, name: string, department: string, role: string|null, episodeCount: int|null}>, crew: list<array{provider: string, ref: string, name: string, department: string, role: string|null, episodeCount: int|null}>}
     */
    public function toArray(Request $request): array
    {
        return [
            'cast' => array_map(self::person(...), $this->credits->cast),
            'crew' => array_map(self::person(...), $this->credits->crew),
        ];
    }

    /**
     * @return array{provider: string, ref: string, name: string, department: string, role: string|null, episodeCount: int|null}
     */
    private static function person(CreditData $credit): array
    {
        return [
            'provider' => $credit->provider,
            'ref' => $credit->personRef,
            'name' => $credit->name,
            'department' => $credit->department->value,
            'role' => $credit->role,
            'episodeCount' => $credit->episodeCount,
        ];
    }
}
