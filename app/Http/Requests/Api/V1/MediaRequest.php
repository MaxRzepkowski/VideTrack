<?php

namespace App\Http\Requests\Api\V1;

use App\Catalog\MediaRef;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\TitleStore;
use App\Http\Requests\Concerns\ReadsMoments;
use App\Library\Data\ExpectedCycle;
use App\Models\MediaItem;
use App\Models\WatchCycle;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * A call addressed to one position: `media/{type}/{ref}`. The route holds the
 * ref's shape; this adds its length and turns a type the instance does not
 * serve (unknown, or a module whose keys are not configured) into a resource
 * that does not exist — 404, not an error on a field the client never sent.
 *
 * Used as is where the target is all there is (reading, clearing a
 * rating); the writes that take fields extend it.
 */
class MediaRequest extends FormRequest
{
    use ReadsMoments;

    protected function prepareForValidation(): void
    {
        abort_unless(app(MediaTypeRegistry::class)->has($this->mediaType()), 404);

        // The address is no field of the request, so it is checked apart from the fields.
        Validator::make(['ref' => $this->mediaRef()], ['ref' => ['max:'.MediaRef::MAX_LENGTH]])->validate();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    public function mediaType(): string
    {
        return (string) $this->route('type');
    }

    public function mediaRef(): string
    {
        return (string) $this->route('ref');
    }

    /**
     * The stored row of the addressed position. A position nobody touched has
     * none yet — reads answer "nothing", writes that need one refuse.
     */
    public function storedItem(): ?MediaItem
    {
        return app(TitleStore::class)->stored($this->mediaType(), $this->mediaRef());
    }

    public function hasIssues(): bool
    {
        return app(MediaTypeRegistry::class)->hasIssues($this->mediaType());
    }

    public function isIssue(): bool
    {
        return app(MediaTypeRegistry::class)->isIssue($this->mediaType());
    }

    /** A part watched on its own with others before it: an episode of a show, not an issue of a comic. */
    public function isEpisode(): bool
    {
        $type = app(MediaTypeRegistry::class)->get($this->mediaType());

        return $type->playable && ! $type->isRoot() && ! $this->isIssue();
    }

    /** The cycle the client saw before confirming a destructive change. */
    public function expectedCycle(): ?ExpectedCycle
    {
        return $this->filled('cycle')
            ? new ExpectedCycle($this->integer('cycle'), $this->filled('cycle_id') ? $this->integer('cycle_id') : null)
            : null;
    }

    /** @return list<mixed> */
    protected function cycleIdRule(): array
    {
        return ['sometimes', 'integer', 'min:1', Rule::prohibitedIf($this->integer('cycle') < WatchCycle::FIRST_REWATCH)];
    }
}
