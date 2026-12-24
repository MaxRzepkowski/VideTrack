<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsIds;
use Illuminate\Foundation\Http\FormRequest;

/** Every list a person, a studio or a network should sit on: it leaves a list that is not named. */
class UpdateCreatorListsRequest extends FormRequest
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
