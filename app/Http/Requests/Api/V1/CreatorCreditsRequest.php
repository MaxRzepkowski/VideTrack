<?php

namespace App\Http\Requests\Api\V1;

use App\Catalog\CompanyRole;
use App\Catalog\Creators\CreatorKind;
use App\Catalog\Creators\CreditFilters;
use App\Catalog\Creators\CreditOrder;
use App\Catalog\Department;
use App\Catalog\MediaTypeRegistry;
use App\Http\Requests\Concerns\ReadsPageNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use LogicException;

/**
 * A creator's titles: a page, and filters that belong to the creator's kind.
 * A person has parts and an order; a company and a network have roles. A
 * filter of the other kind is refused rather than ignored, so a client never
 * reads an unfiltered list as a filtered one.
 */
class CreatorCreditsRequest extends FormRequest
{
    use ReadsPageNumber;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Asked only once a request is checked: the spec is written from these rules without a route.
        $ofPerson = fn (): bool => $this->kind() === CreatorKind::Person;
        $ofCompany = fn (): bool => ! $ofPerson();

        return [
            ...$this->pageNumberRules(),
            'type' => ['sometimes', Rule::in(array_keys(app(MediaTypeRegistry::class)->all()))],
            'department' => ['sometimes', Rule::enum(Department::class), Rule::prohibitedIf($ofCompany)],
            'sort' => ['sometimes', Rule::enum(CreditOrder::class), Rule::prohibitedIf($ofCompany)],
            'role' => ['sometimes', Rule::enum(CompanyRole::class), Rule::prohibitedIf($ofPerson)],
        ];
    }

    public function kind(): CreatorKind
    {
        $kind = $this->route('kind');

        return CreatorKind::from(is_string($kind) ? $kind : throw new LogicException('A creator route names its kind.'));
    }

    public function filters(): CreditFilters
    {
        return new CreditFilters(
            type: $this->filled('type') ? $this->string('type')->toString() : null,
            department: $this->enum('department', Department::class),
            role: $this->enum('role', CompanyRole::class),
            order: $this->enum('sort', CreditOrder::class) ?? CreditOrder::Catalog,
        );
    }
}
