<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsIds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The drag & drop payload of the lists index: every list id in the new
 * manual order.
 */
class ReorderListsRequest extends FormRequest
{
    use ReadsIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->idRules('list_ids');
    }

    /**
     * @return list<int>
     */
    public function listIds(): array
    {
        return $this->ids('list_ids');
    }
}
