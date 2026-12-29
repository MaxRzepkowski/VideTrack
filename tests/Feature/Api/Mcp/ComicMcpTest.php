<?php

use App\Actions\Library\MarkWatched;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    enableComicsModule();
    $entries = [
        ['id' => 100, 'issue_number' => '0', 'name' => 'Prelude'],
        ['id' => 101, 'issue_number' => '500', 'name' => 'Signal'],
        ['id' => 102, 'issue_number' => '500A', 'name' => 'Echo'],
    ];
    $row = fn (array $entry) => $entry + ['volume' => ['id' => 42], 'store_date' => '2000-12-15', 'cover_date' => '2001-01-31'];
    Http::fake([
        '*/volume/*' => Http::response(['status_code' => 1, 'results' => ['id' => 42, 'name' => 'The Signal', 'issues' => $entries, 'count_of_issues' => 3]]),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => array_map($row, $entries)]),
        '*/issue/*' => function (Request $request) use ($entries, $row) {
            preg_match('/4000-(\d+)/', $request->url(), $ids);

            return Http::response(['status_code' => 1, 'results' => $row($entries[(int) $ids[1] - 100])]);
        },
    ]);
    $this->user = apiUser();
    $this->series = ['type' => 'comic', 'ref' => '42'];
});

test('a printed number resolves to the issue ref from the volume index alone', function (string $number, string $ref) {
    mcpTool('get_title', $this->series + ['issue_number' => $number])
        ->assertJsonPath('result.structuredContent.meta.issues.0.type', 'issue')
        ->assertJsonPath('result.structuredContent.meta.issues.0.ref', $ref)
        ->assertJsonPath('result.structuredContent.data.state.nextEpisode.ref', '42:100');
    expect(MediaItem::query()->exists())->toBeFalse();
    Http::assertSentCount(1);
})->with([['0', '42:100'], ['#500', '42:101'], ['500a', '42:102']]);

test('the first issue in an old volume count remains read when inspected through MCP', function (bool $indexed) {
    if ($indexed) {
        mcpTool('log_progress', $this->series + ['set' => 1])->assertJsonPath('result.isError', false);
    } else {
        $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 3]]);
        MediaUserState::factory()->for($this->user)->for($series, 'mediaItem')->create(['status' => 'in_progress', 'progress' => 1]);
        projectLibrary($this->user);
    }

    mcpTool('get_title', ['type' => 'issue', 'ref' => '42:100'])
        ->assertJsonPath('result.structuredContent.data.state.watched', true);
    mcpTool('get_title', $this->series)
        ->assertJsonPath('result.structuredContent.data.state.nextEpisode.ref', '42:101');
    expect($this->user->plays()->exists())->toBeFalse()
        ->and(MediaItem::query()->where('type', 'issue')->count())->toBe($indexed ? 3 : 0);
    Http::assertSentCount(2);
})->with([true, false]);

test('marking a later issue through MCP asks once before saving and honours the answer', function (bool $skip) {
    $issue = ['type' => 'issue', 'ref' => '42:101'];
    mcpTool('mark_watched', $issue)
        ->assertJsonPath('result.structuredContent.meta.earlierIssues', 1)
        ->assertJsonPath('result.structuredContent.meta.created', 0);
    expect(Play::query()->exists())->toBeFalse();

    mcpTool('mark_watched', $issue + ($skip ? ['drop_earlier' => 1] : ['ask_earlier' => false]))
        ->assertJsonPath('result.structuredContent.states.comic:42.watchedEpisodes', 1)
        ->assertJsonPath('result.structuredContent.states.comic:42.nextEpisode.ref', $skip ? '42:102' : '42:100');
    mcpTool('mark_watched', ['type' => 'issue', 'ref' => '42:102'])
        ->assertJsonPath('result.structuredContent.meta.created', 1);
    mcpRefusal(mcpTool('log_progress', $this->series + ['set' => 3]));
    expect($this->user->plays()->count())->toBe($skip ? 3 : 2);
})->with([true, false]);

test('the MCP clear tools forward the cycle that the reader confirmed', function (string $tool, array $fields) {
    mcpTool('mark_watched', $this->series + ['next_issue' => true])->assertJsonPath('result.isError', false);
    $first = $this->user->plays()->sole();
    mcpTool('start_rewatch', $this->series)->assertJsonPath('result.structuredContent.data.state.cycle', 2);
    mcpTool('cancel_rewatch', $this->series + ['cycle' => 2])->assertJsonPath('result.isError', false);

    mcpRefusal(mcpTool($tool, $this->series + $fields + ['cycle' => 2]));
    expect($this->user->plays()->sole()->id)->toBe($first->id);
    mcpTool($tool, $this->series + $fields + ['cycle' => 1])->assertJsonPath('result.isError', false);
    expect($this->user->plays()->exists())->toBeFalse();
})->with([
    ['unmark_watched', []],
    ['set_status', ['status' => 'none', 'discard_progress' => true]],
]);

test('a late MCP confirmation cannot erase a reread that reused the same number', function (string $tool, array $fields) {
    $this->freezeTime();
    mcpTool('mark_watched', $this->series + ['next_issue' => true])->assertJsonPath('result.isError', false);
    $first = $this->user->plays()->sole();
    $restart = fn () => mcpTool('start_rewatch', $this->series)
        ->assertJsonPath('result.structuredContent.data.state.cycle', 2)
        ->json('result.structuredContent.data.state.cycleId');

    $previous = $restart();
    mcpTool('cancel_rewatch', $this->series + ['cycle' => 2, 'cycle_id' => $previous])
        ->assertJsonPath('result.isError', false);
    expect(mcpRefusal(mcpTool('cancel_rewatch', $this->series + ['cycle' => 2, 'cycle_id' => $previous])))
        ->toBe(__('media.history_changed_reload'));
    $current = $restart();
    expect($previous)->toBeInt()->and($current)->toBeInt()->not->toBe($previous);
    mcpTool('mark_watched', $this->series + ['next_issue' => true])
        ->assertJsonPath('result.structuredContent.data.state.cycleId', $current);

    $request = $this->series + $fields + ['cycle' => 2];
    expect(mcpRefusal(mcpTool($tool, $request + ['cycle_id' => $previous])))->toBe(__('media.history_changed_reload'));
    expect($this->user->plays()->count())->toBe(2);
    mcpTool($tool, $request + ['cycle_id' => $current])->assertJsonPath('result.isError', false);
    expect($this->user->plays()->sole()->id)->toBe($first->id);
})->with([
    ['unmark_watched', []],
    ['set_status', ['status' => 'none', 'discard_progress' => true]],
    ['cancel_rewatch', []],
]);

test('the progress tab lists only the roots of an active comic and show, including pauses but excluding drops', function () {
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    app(MarkWatched::class)->execute($this->user, episodeOf($show, 1, 1), WatchedAt::now());
    mcpTool('mark_watched', $this->series + ['next_issue' => true])->assertJsonPath('result.isError', false);
    mcpTool('get_library', ['tab' => 'progress'])->assertJsonPath('result.structuredContent.meta.total', 2);
    mcpTool('get_library', ['type' => 'comic'])->assertJsonPath('result.structuredContent.data.0.ref', '42');
    mcpTool('get_library', ['type' => 'issue'])->assertJsonPath('result.structuredContent.data.0.ref', '42:100');
    mcpTool('set_status', $this->series + ['status' => 'on_hold'])->assertJsonPath('result.isError', false);
    mcpTool('get_library', ['type' => 'comic', 'tab' => 'progress'])
        ->assertJsonPath('result.structuredContent.meta.total', 1)
        ->assertJsonPath('result.structuredContent.data.0.state.status', 'on_hold');
    mcpTool('set_status', $this->series + ['status' => 'dropped'])->assertJsonPath('result.isError', false);
    mcpTool('get_library', ['tab' => 'progress'])
        ->assertJsonPath('result.structuredContent.meta.total', 1)
        ->assertJsonPath('result.structuredContent.data.0.type', 'show');
});

test('comic tools resolve the next issue, skip and resume, finish and undo a reread', function () {
    mcpTool('mark_watched', $this->series + ['next_issue' => true, 'watched_at' => 'release'])
        ->assertJsonPath('result.structuredContent.data.ref', '42:100')
        ->assertJsonPath('result.structuredContent.meta.created', 1);
    expect($this->user->plays()->sole()->watched_at->toDateString())->toBe('2000-12-15');
    mcpTool('get_library', ['type' => 'comic', 'tab' => 'progress'])
        ->assertJsonPath('result.structuredContent.data.0.ref', '42');

    mcpTool('set_status', ['type' => 'issue', 'ref' => '42:101', 'status' => 'dropped'])
        ->assertJsonPath('result.structuredContent.states.comic:42.skippedEpisodes', 1);
    mcpTool('set_status', $this->series + ['status' => 'on_hold'])
        ->assertJsonPath('result.structuredContent.data.state.status', 'on_hold');
    mcpTool('set_status', $this->series + ['status' => 'none'])
        ->assertJsonPath('result.structuredContent.data.state.nextEpisode.ref', '42:102');
    mcpTool('mark_watched', $this->series + ['all_issues' => true])
        ->assertJsonPath('result.structuredContent.meta.created', 1);
    mcpTool('start_rewatch', $this->series)
        ->assertJsonPath('result.structuredContent.data.state.cycle', 2);
    mcpTool('mark_watched', $this->series + ['next_issue' => true])
        ->assertJsonPath('result.structuredContent.data.ref', '42:100');
    mcpTool('cancel_rewatch', $this->series + ['cycle' => 2])
        ->assertJsonPath('result.structuredContent.data.state.watchedEpisodes', 2)
        ->assertJsonPath('result.structuredContent.data.state.skippedEpisodes', 1);
    expect($this->user->plays()->count())->toBe(3);
    mcpTool('unmark_watched', $this->series)->assertJsonPath('result.isError', false);
    expect($this->user->plays()->exists())->toBeFalse();
});
