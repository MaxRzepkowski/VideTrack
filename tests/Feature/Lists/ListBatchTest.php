<?php

use App\Actions\Library\AddTitlesToList;
use App\Actions\Library\DuplicateList;
use App\Http\Requests\Api\V1\AddListItemsRequest;
use App\Library\Events\ListItemAdded;
use App\Library\ListAddOutcome;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

test('adding stored titles, retrying and copying read once per batch regardless of length', function () {
    $reads = fn (Closure $work): array => array_values(array_filter(queriesRunBy($work),
        fn (QueryExecuted $query): bool => str_starts_with($query->sql, 'select')));
    $baseline = [];
    foreach ([1, AddListItemsRequest::MAX_ITEMS] as $count) {
        $user = User::factory()->create();
        $list = $user->watchlist();
        $positions = MediaItem::factory()->movie()->count($count)->create()
            ->map(fn (MediaItem $item) => ['type' => $item->type, 'ref' => $item->provider_ref])->all();

        $add = fn () => app(AddTitlesToList::class)->execute($user, $list, $positions, 'en');
        $copy = fn () => app(DuplicateList::class)->execute($user, $list->load('items'));
        foreach ([$add, $add, $copy] as $index => $operation) {
            $queries = $reads($operation);
            expect($queries)->not->toBeEmpty();
            if ($count === 1) {
                $baseline[$index] = $queries;
            } else {
                expectSameQueries($baseline[$index], $queries);
            }
        }
    }
});

test('another insert after the membership read leaves one position and no duplicate announcement', function () {
    $user = User::factory()->create();
    $list = $user->watchlist();
    [$first, $second] = MediaItem::factory()->movie()->count(2)->create()->all();
    Event::fake([ListItemAdded::class]);
    $competing = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$competing, $list, $first) {
        if ($competing && str_starts_with($sql, 'insert into "list_items"')) {
            $competing = false;
            placeOnList($list, ['media_item_id' => $first->id]);
        }
    });

    $results = app(AddTitlesToList::class)->execute($user, $list, [
        ['type' => $first->type, 'ref' => $first->provider_ref],
        ['type' => $second->type, 'ref' => $second->provider_ref],
    ], 'en');

    expect(array_column($results, 'outcome'))->toBe([ListAddOutcome::Present, ListAddOutcome::Added])
        ->and($list->items()->pluck('media_item_id')->all())->toBe([$first->id, $second->id]);
    Event::assertDispatchedTimes(ListItemAdded::class, 1);
    Event::assertDispatched(ListItemAdded::class, fn (ListItemAdded $event): bool => $event->target->itemId === $second->id);
});
