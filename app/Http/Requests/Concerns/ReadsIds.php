<?php

namespace App\Http\Requests\Concerns;

/** The full set of ids a write names in one field: list ids, or a list's item ids in their new order. */
trait ReadsIds
{
    /**
     * @return array<string, list<string>>
     */
    protected function idRules(string $field): array
    {
        return [
            $field => ['present', 'array'],
            "{$field}.*" => ['integer'],
        ];
    }

    /**
     * Read the way the `integer` rule judges: an id the rule let through is
     * never left out, which in a full set would mean "take it off".
     *
     * @return list<int>
     */
    protected function ids(string $field): array
    {
        return array_values(array_map(fn (mixed $id): int => (int) filter_var($id, FILTER_VALIDATE_INT), $this->array($field)));
    }
}
