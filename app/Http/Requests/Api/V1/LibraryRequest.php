<?php

namespace App\Http\Requests\Api\V1;

use App\Catalog\MediaTypeRegistry;
use App\Enums\LibraryTab;
use App\Library\HistoryGrouping;
use App\Library\RatingScale;
use Illuminate\Validation\Rule;

class LibraryRequest extends PageRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $types = app(MediaTypeRegistry::class);

        return [
            'tab' => ['sometimes', Rule::enum(LibraryTab::class)],
            // In the history, a show or season type lists the shows or seasons watched in.
            // Grouped by title, only a title's own type can match a row.
            'type' => ['sometimes', Rule::in($this->grouping() === HistoryGrouping::Title ? $types->rootCodes() : array_keys($types->all()))],
            // One row per title in the history (a show for its episodes) instead of one per position watched.
            'by' => ['sometimes', Rule::enum(HistoryGrouping::class), Rule::prohibitedIf(fn (): bool => $this->tab() !== LibraryTab::History)],
            // Only what the user rated at least this: "my tens" is min_rating=10.
            'min_rating' => ['sometimes', 'integer', 'between:'.RatingScale::MIN.','.RatingScale::MAX],
            ...parent::rules(),
        ];
    }

    public function tab(): LibraryTab
    {
        return LibraryTab::tryFrom((string) $this->string('tab', strict: true)) ?? LibraryTab::History;
    }

    public function grouping(): HistoryGrouping
    {
        return HistoryGrouping::tryFrom((string) $this->string('by', strict: true)) ?? HistoryGrouping::Position;
    }

    public function minRating(): ?int
    {
        return $this->filled('min_rating') ? $this->integer('min_rating') : null;
    }

    public function mediaType(): ?string
    {
        return $this->filled('type') ? (string) $this->string('type') : null;
    }
}
