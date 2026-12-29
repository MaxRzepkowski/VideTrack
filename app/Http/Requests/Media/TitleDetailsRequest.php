<?php

namespace App\Http\Requests\Media;

use App\Catalog\Data\IssueEntry;
use App\Catalog\MediaRef;
use App\Http\Requests\Concerns\ReadsForgivingQuery;
use Illuminate\Foundation\Http\FormRequest;

class TitleDetailsRequest extends FormRequest
{
    use ReadsForgivingQuery;

    /**
     * Ignore malformed links. Truncating a long printed number could select
     * a different issue, and zero is a valid number.
     *
     * @return array{page: int, number: string, id: string}
     */
    public function issueQuery(): array
    {
        $number = $this->text('number') ?? '';
        $part = $this->text('part') ?? '';

        return [
            'page' => max(1, $this->integer('page', 1, strict: true)),
            'number' => mb_strlen($number) <= IssueEntry::MAX_NUMBER_LENGTH ? $number : '',
            'id' => strlen($part) <= MediaRef::MAX_LENGTH && preg_match('/^[1-9][0-9]*$/D', $part) === 1 ? $part : '',
        ];
    }
}
