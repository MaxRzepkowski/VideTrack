<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsIds;

class UpdateListsRequest extends MediaRequest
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
