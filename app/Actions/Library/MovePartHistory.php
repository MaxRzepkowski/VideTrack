<?php

namespace App\Actions\Library;

use App\Catalog\Hierarchy;
use App\Exceptions\CannotMoveHistory;
use App\Library\Events\PartHistoryMoved;
use App\Library\LibraryHolders;
use App\Library\MutationContext;
use App\Models\ListItem;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** Move one viewer's holdings. Everyone else keeps their own archive entry. */
final readonly class MovePartHistory
{
    public function __construct(
        private Hierarchy $hierarchy,
        private LibraryHolders $holders,
        private MutationContext $mutations,
    ) {}

    /** @return array{from: MediaItem, to: MediaItem} */
    public function execute(User $user, MediaItem $source, int $targetId, string $targetRef): array
    {
        return DB::transaction(function () use ($user, $source, $targetId, $targetRef): array {
            // Recheck both identities after the choice was displayed. A number
            // can now name another episode, or the source may have returned.
            $items = MediaItem::query()->whereKey([$source->id, $targetId])->where('type', 'episode')
                ->with('parent.parent')->orderBy('id')->lockForUpdate()->get();
            $from = $items->find($source->id);
            $to = $items->find($targetId);
            if ($from === null || $from->gone_at === null || $from->provider_ref !== $source->provider_ref
                || $to === null || $to->gone_at !== null || $to->provider_ref !== $targetRef
                || $to->provider !== $from->provider || $to->parent?->gone_at !== null) {
                throw new CannotMoveHistory;
            }

            $root = $this->hierarchy->loadedRootOf($from);
            if ($root->type !== 'show' || $root->gone_at !== null || $root->id !== $this->hierarchy->loadedRootOf($to)->id
                || $this->holders->heldBy($user->id, collect([$from->id]))->isEmpty()) {
                throw new CannotMoveHistory;
            }

            // Cycles belong to the show. Keeping every play row also keeps
            // its cycle, precision, timestamp and original import source.
            $user->plays()->where('media_item_id', $from->id)->toBase()->update(['media_item_id' => $to->id]);

            foreach ([$user->ratings(), $user->favorites()] as $marks) {
                $alreadyThere = (clone $marks)->where('media_item_id', $to->id)->exists();
                $old = $marks->where('media_item_id', $from->id)->toBase();
                if ($alreadyThere) {
                    $old->delete();
                } else {
                    $old->update(['media_item_id' => $to->id]);
                }
            }

            $this->moveLists($user, $from, $to);

            Event::dispatch(new PartHistoryMoved($user->id, $this->mutations->current(), $root->id, $from->id, $to->id));

            return ['from' => $from, 'to' => $to];
        });
    }

    /** Keep the existing position on shared lists and the old slot everywhere else. */
    private function moveLists(User $user, MediaItem $from, MediaItem $to): void
    {
        $items = ListItem::query()->whereIn('list_id', $user->lists()->select('id'));
        $alreadyThere = (clone $items)->where('media_item_id', $to->id)->pluck('list_id');

        $items->where('media_item_id', $from->id);
        (clone $items)->whereIn('list_id', $alreadyThere)->delete();
        $items->toBase()->update(['media_item_id' => $to->id]);
    }
}
