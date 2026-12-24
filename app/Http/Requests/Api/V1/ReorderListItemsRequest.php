<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsIds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The drag & drop payload: every list-item id in the new manual order.
 */
class ReorderListItemsRequest extends FormRequest
{
    use ReadsIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->idRules('item_ids');
    }

    /**
     * @return list<int>
     */
    public function itemIds(): array
    {
        return $this->ids('item_ids');
    }
}
