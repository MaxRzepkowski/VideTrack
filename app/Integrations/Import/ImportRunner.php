<?php

namespace App\Integrations\Import;

use App\Actions\Library\AddToList;
use App\Actions\Library\BackfillCreatorFollow;
use App\Actions\Library\BackfillCycle;
use App\Actions\Library\BackfillDrop;
use App\Actions\Library\BackfillFollow;
use App\Actions\Library\BackfillIssueReads;
use App\Actions\Library\BackfillPlay;
use App\Actions\Library\BackfillRating;
use App\Actions\Library\BackfillStatus;
use App\Actions\Library\CreateList;
use App\Actions\Library\SetFavorite;
use App\Catalog\Creators\CreatorKind;
use App\Catalog\Creators\CreatorPages;
use App\Catalog\Creators\CreatorRef;
use App\Catalog\Creators\Creators;
use App\Catalog\Creators\UnknownCreator;
use App\Enums\PlayOutcome;
use App\Integrations\Import\Contracts\ImportSource;
use App\Integrations\Import\Data\ImportInput;
use App\Integrations\Import\Data\ImportListRef;
use App\Integrations\Import\Data\ImportOutcome;
use App\Integrations\Import\Data\ImportSelection;
use App\Integrations\Import\Rows\CompanyListRow;
use App\Integrations\Import\Rows\CreatorFollowRow;
use App\Integrations\Import\Rows\EpisodeRunRow;
use App\Integrations\Import\Rows\HiddenEventRow;
use App\Integrations\Import\Rows\ImportRow;
use App\Integrations\Import\Rows\ListRow;
use App\Integrations\Import\Rows\MediaRow;
use App\Integrations\Import\Rows\PersonListRow;
use App\Integrations\Import\Rows\PreferenceRow;
use App\Integrations\Import\Rows\ProfileRow;
use App\Integrations\Import\Rows\SkipRow;
use App\Library\BackfillBatch;
use App\Library\BackfillOutcome;
use App\Library\Data\IssueReadMapping;
use App\Library\Data\ListTarget;
use App\Library\LibraryProjector;
use App\Library\RatingScale;
use App\Library\RecordKind;
use App\Library\ScrobbleDedup;
use App\Models\MediaList;
use App\Models\TaskRun;
use App\Models\User;
use App\Support\ExternalServiceException;
use App\Tasks\ProgressReporter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Traits\Localizable;
use LogicException;

/**
 * One import, whatever the source: the source turns its input into rows,
 * the runner places each row and writes it through the library's actions
 * in their backfill flavour — additive, idempotent, dated at the source.
 * The job around it only deals with the queue and the task run.
 */
final readonly class ImportRunner
{
    use Localizable;

    /** Bound the buffer even when a file contains only undated readings. */
    private const READING_BATCH = 1000;

    public function __construct(
        private ImportCatalog $catalog,
        private ImportIssueHistory $readings,
        private Creators $creators,
        private CreatorPages $pages,
        private ScrobbleDedup $dedup,
        private BackfillCycle $cycle,
        private BackfillIssueReads $issueReads,
        private BackfillPlay $play,
        private ImportPlays $plays,
        private BackfillDrop $drop,
        private BackfillRating $rate,
        private BackfillStatus $status,
        private SetFavorite $favorite,
        private AddToList $addToList,
        private CreateList $createList,
        private BackfillFollow $follow,
        private BackfillCreatorFollow $creatorFollow,
        private AccountRows $account,
        private LibraryProjector $projector,
    ) {}

    /**
     * The source reads in the user's language, so what it refuses a file or
     * an account with reads as the rest of the report does.
     */
    public function run(User $user, ImportSource $source, ImportInput $input, ImportSelection $selection, TaskRun $task): ImportOutcome
    {
        // A file can bring thousands of plays on a few hundred titles: each
        // title is projected once, when the run ends, not once per play.
        return $this->projector->deferring($user, function () use ($user, $source, $input, $selection, $task): ImportOutcome {
            return $this->withLocale($user->preferredLocale(), fn (): ImportOutcome => $this->runIn($user, $source, $input, $selection, $task));
        });
    }

    private function runIn(User $user, ImportSource $source, ImportInput $input, ImportSelection $selection, TaskRun $task): ImportOutcome
    {
        $manifest = $source->analyze($input);

        if (! $manifest->valid) {
            return ImportOutcome::refused((string) $manifest->error);
        }

        $progress = new ProgressReporter($task);
        // A retry starts with empty lookups, even when the runner is reused.
        $run = new ImportRun($user, $user->preferredLocale(), BackfillBatch::begin($user, $task), clone $this->catalog, clone $this->readings);
        $total = $manifest->total($selection);
        $processed = 0;
        $rows = $source->rows($input, $selection);

        $undated = [];
        try {
            foreach ($rows as $row) {
                $reading = $row instanceof MediaRow && $row->undatedIssueRead;
                if ($undated !== [] && (! $reading || count($undated) === self::READING_BATCH)) {
                    $this->restoreUndatedIssues($run, $undated);
                    $processed += count($undated);
                    $undated = [];
                    $progress->report(fn (): string => $run->progress($processed, $total, $input));
                }
                if ($reading) {
                    $undated[] = $row;

                    continue;
                }

                $this->apply($run, $row);
                $processed++;
                $progress->report(fn (): string => $run->progress($processed, $total, $input));
            }

            if ($undated !== []) {
                $this->restoreUndatedIssues($run, $undated);
                $processed += count($undated);
                $progress->report(fn (): string => $run->progress($processed, $total, $input));
            }

            $run->finishHistory($input);
        } finally {
            // A retry finds written what the attempt before it wrote, so its
            // writes announce nothing; that attempt may have been killed
            // before projecting them. Whatever the run placed is projected.
            $this->projector->projectItems($user, $run->placedIds());
        }

        $position = $rows->getReturn();

        return $run->report($total, $processed, $input->kind === ImportInputKind::Connection && is_array($position) ? $position : null);
    }

    private function apply(ImportRun $run, ImportRow $row): void
    {
        match (true) {
            $row instanceof SkipRow => $row->unrecognized ? $run->unrecognized($row->key, $row->replace) : $run->skip($row->key, $row->replace),
            $row instanceof ListRow => $this->list($run, $row->list),
            $row instanceof PersonListRow => $this->creatorOnList($run, $row->list, new CreatorRef(CreatorKind::Person, $row->provider, $row->ref), $row->name, $row->addedAt),
            $row instanceof CompanyListRow => $this->creatorOnList($run, $row->list, new CreatorRef($row->kind, $row->provider, $row->ref), $row->name, $row->addedAt),
            $row instanceof MediaRow => $this->media($run, $row),
            $row instanceof EpisodeRunRow => $this->episodes($run, $row),
            $row instanceof CreatorFollowRow => $this->creatorFollow($run, $row),
            $row instanceof ProfileRow, $row instanceof PreferenceRow, $row instanceof HiddenEventRow => $this->account->write($run, $row),
            default => throw new LogicException('An import row of a kind the runner does not know: '.$row::class),
        };
    }

    private function media(ImportRun $run, MediaRow $row): void
    {
        $item = $run->place($row->subject);

        if ($item === null) {
            return;
        }

        $user = $run->user;

        foreach ($row->cycles as $cycle) {
            // A run the library held already stands; a title without runs takes none.
            $outcome = $run->restoreReading($item, function () use ($user, $item, $cycle): BackfillOutcome {
                $held = $this->cycle->execute($user, $item, $cycle->number, $cycle->startedAt);

                return $held === null ? BackfillOutcome::Refused : BackfillOutcome::ofChange($held->wasRecentlyCreated);
            });
            if ($outcome !== null) {
                $run->record(ImportedKind::Cycles, $outcome);
            }
        }

        $this->plays->write($run, $item, $row->subject->label, $row->plays);

        if ($row->rating !== null) {
            if (RatingScale::holds($row->rating->value)) {
                $run->record(ImportedKind::Ratings, $this->rate->execute($user, $item, $row->rating->value, $row->rating->at));
            } else {
                $run->skip('import.skip_rating_off_scale', ['label' => $row->subject->label, 'rating' => $row->rating->value, 'min' => RatingScale::MIN, 'max' => RatingScale::MAX]);
            }
        }

        if ($row->status !== null) {
            $status = $row->status;
            $run->afterHistory(fn () => $run->record(ImportedKind::Statuses, $this->status->execute(
                $user, $item, $status->status, $run->batch, $status->at, $status->progress,
                $status->updatedAt, $status->record,
            )));
        }

        if ($row->drop !== null) {
            $drop = $row->drop;
            $run->afterHistory(fn () => $run->record(ImportedKind::Drops, $this->drop->execute($user, $item, $drop->at, $run->batch, $drop->amount)));
        }

        if ($row->watchlist !== null) {
            $run->record(ImportedKind::ListItems, BackfillOutcome::ofChange($this->addToList->execute($user, $user->watchlist(), ListTarget::item($item->id), $row->watchlist->at)));
        }

        if ($row->favorite !== null) {
            $run->record(ImportedKind::Favorites, BackfillOutcome::ofChange($this->favorite->execute($user, $item, true, $row->favorite->at)));
        }

        foreach ($row->lists as $entry) {
            $run->record(ImportedKind::ListItems, BackfillOutcome::ofChange($this->addToList->execute($user, $this->list($run, $entry->list), ListTarget::item($item->id), $entry->addedAt)));
        }

        if ($row->follow !== null) {
            $item->parent_id === null
                ? $run->record(ImportedKind::Follows, $this->follow->execute($user, $item, $row->follow))
                : $run->skip('import.skip_follow_of_a_part', ['label' => $row->subject->label]);
        }
    }

    /** @param list<MediaRow> $rows */
    private function restoreUndatedIssues(ImportRun $run, array $rows): void
    {
        $volumes = $parts = $pending = [];
        foreach ($rows as $row) {
            $subject = $row->subject;
            $series = $run->issueSeries($subject);
            if ($series === null || $subject->ref === null) {
                continue;
            }

            $mapping = $run->placeIssues($series, [$subject->ref]);
            if ($mapping === null) {
                continue;
            }
            $issue = $mapping->issues[0] ?? null;
            if ($issue !== null && $subject->sourceId !== null && $issue->source_id !== $subject->sourceId) {
                $run->unrecognized('import.skip_no_match', ['label' => $subject->label, 'ids' => $subject->ref]);

                continue;
            }

            $volumes[$series->id] = $series;
            if ($issue !== null) {
                $parts[$series->id][] = $issue;
            } else {
                $pending[$series->id][] = $subject->ref;
            }
        }

        foreach ($volumes as $id => $series) {
            $reading = new IssueReadMapping($parts[$id] ?? [], $pending[$id] ?? []);
            $run->restoreReading($series, fn () => $this->issueReads->execute($run->user, $series, $reading, batch: $run->batch));
        }
    }

    /**
     * The bell on a creator. A collection the provider no longer serves, or
     * one this instance has no provider for, is reported like a title.
     */
    private function creatorFollow(ImportRun $run, CreatorFollowRow $row): void
    {
        try {
            $run->record(ImportedKind::Follows, $run->waitingOutBusy(fn (): BackfillOutcome => $this->creatorFollow->execute($run->user, $row->creator, $row->name, $row->mode, $run->locale)));
        } catch (UnknownCreator) {
            $run->skip('import.skip_no_provider', ['label' => $row->name, 'provider' => $row->creator->provider, 'type' => $row->creator->kind->value]);
        } catch (ExternalServiceException $e) {
            $run->notPlaced($row->name, $e);
        }
    }

    /**
     * One play per episode of the run, all on the row's date. The first
     * episode the provider cannot place ends the run — the season is shorter
     * there, or numbered differently — and is reported once. A show the
     * provider does not know at all is reported by its ids.
     */
    private function episodes(ImportRun $run, EpisodeRunRow $row): void
    {
        for ($number = $row->first; $number <= $row->last; $number++) {
            $item = $run->placeEpisode($row, $number);
            if ($item === null) {
                return;
            }

            $run->record(ImportedKind::Plays, $this->dedup->heldOutcome($run->user, $item, $row->at, $row->dating, $row->precision, PlayOutcome::Completed, RecordKind::History)
                ?? $this->play->execute($run->user, $item, $row->at, dating: $row->dating, precision: $row->precision, batch: $run->batch));
        }
    }

    /**
     * The target for an imported list: the watchlist for its system key,
     * otherwise the user's own list of the same title (the n-th of that
     * title for the source's n-th, in the user's order) — made when missing,
     * left as it is when present. Looked up once per run.
     */
    private function list(ImportRun $run, ImportListRef $ref): MediaList
    {
        return $run->list($ref->key(), function () use ($run, $ref): MediaList {
            $user = $run->user;

            if ($ref->systemKey === MediaList::SYSTEM_WATCHLIST) {
                return $user->watchlist();
            }

            $existing = $user->lists()->where('title', $ref->title)->whereNull('system_key')
                ->orderBy('position')->orderBy('id')->skip($ref->occurrence - 1)->first();

            return $existing ?? $this->createList->execute($user, $ref->title, $ref->description, $ref->isPublic);
        });
    }

    /**
     * A person or a company on a list restores from the row alone (provider,
     * ref, name) — no provider round-trip; the creator's page fills in the
     * rest later. Creators never land on system lists.
     */
    private function creatorOnList(ImportRun $run, ImportListRef $ref, CreatorRef $creator, string $name, ?CarbonImmutable $addedAt): void
    {
        $list = $this->list($run, $ref);

        if ($list->system_key !== null) {
            return;
        }

        // The same door as the bell: a creator no provider here serves has no
        // row to make, whatever the file says.
        if (! $this->pages->serves($creator)) {
            $run->skip('import.skip_no_provider', ['label' => $name, 'provider' => $creator->provider, 'type' => $creator->kind->value]);

            return;
        }

        $row = $this->creators->firstOrCreateNamed($creator, $name);

        $run->record(ImportedKind::ListItems, BackfillOutcome::ofChange($this->addToList->execute($run->user, $list, ListTarget::creator($creator->kind, $row->id), $addedAt)));
    }
}
