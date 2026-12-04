<?php

namespace App\Http\Resources\Api\V1;

use App\Catalog\Data\CompanyCredit;
use App\Catalog\Data\CreditedTitle;
use App\Catalog\Data\PersonCredit;
use App\Library\Data\UserMediaState;
use Illuminate\Http\Request;

/**
 * One title in a creator's catalogue, with the user's state and what the
 * creator did on it: a person's parts (`credits`, each a department and the
 * character or job), a company's or network's `roles` and the shelf the
 * title sits on.
 *
 * @mixin CreditedTitle
 */
class CreditedTitleResource extends ApiResource
{
    public function __construct(private readonly CreditedTitle $title, private readonly ?UserMediaState $state = null)
    {
        parent::__construct($title);
    }

    /**
     * @return array{media: array<array-key, mixed>, credits?: list<array{department: string, role: string|null}>, roles?: list<string>, category?: string}
     */
    public function toArray(Request $request): array
    {
        $media = (new MediaSummaryResource($this->title->media, $this->state))->resolve($request);
        $people = array_values(array_filter($this->title->credits, fn (PersonCredit|CompanyCredit $credit): bool => $credit instanceof PersonCredit));
        $companies = array_values(array_filter($this->title->credits, fn (PersonCredit|CompanyCredit $credit): bool => $credit instanceof CompanyCredit));

        if ($companies === []) {
            return [
                'media' => $media,
                'credits' => array_map(fn (PersonCredit $credit): array => ['department' => $credit->department->value, 'role' => $credit->role], $people),
            ];
        }

        return [
            'media' => $media,
            'roles' => array_values(array_unique(array_map(fn (CompanyCredit $credit): string => $credit->role->value, $companies))),
            'category' => $companies[0]->category->value,
        ];
    }
}
