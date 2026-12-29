<?php

namespace App\Integrations\Import;

use App\Catalog\Contracts\SupportsIssues;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\ResolvedMedia;
use App\Catalog\ExternalIdResolver;
use App\Catalog\HierarchyPath;
use App\Catalog\IssueCatalog;
use App\Catalog\IssueOrder;
use App\Catalog\ItemNotFoundException;
use App\Catalog\MediaKind;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Catalog\TitleStore;
use App\Integrations\Import\Data\MediaSubject;
use App\Integrations\Import\Rows\EpisodeRunRow;
use App\Library\Data\IssueReadMapping;
use App\Models\MediaItem;
use App\Support\ExternalServiceException;
use App\Support\NotFoundAtService;
use LogicException;

/** Resolve titles and their parts once per run, keeping successful and failed lookups local to that run. */
final class ImportCatalog
{
    /** @var array<string, MediaItem> provider coordinates => persisted item */
    private array $resolved = [];

    /** @var array<int, MediaItem> id => a parent met in this run, its own parent loaded */
    private array $parents = [];

    /** @var array<int, array<string, MediaItem>> local issues by stable identity, including archived issues */
    private array $issues = [];

    /** @var array<int, true|ExternalServiceException> one provider lookup per series, including failures */
    private array $checked = [];

    /** @var array<string, bool> unresolved coordinates => whether the title was unknown, for the next row asking */
    private array $unplaced = [];

    public function __construct(
        private readonly MediaTypeRegistry $types,
        private readonly TitleStore $persist,
        private readonly ProviderRegistry $providers,
        private readonly IssueCatalog $catalog,
        private readonly ExternalIdResolver $resolver,
        private readonly TitleMatcher $titles,
        private readonly HierarchyPath $hierarchy,
    ) {}

    /**
     * Direct coordinates go straight to the catalog; foreign ids are
     * translated first, then — when the source allows it — the title is
     * searched by name. A title nobody can place is skipped with what was
     * tried, so the report reads "missing" and "unknown" apart.
     */
    public function subject(ImportRun $run, MediaSubject $subject): ?MediaItem
    {
        if ($subject->isDirect() && $subject->path !== []) {
            $below = $this->hierarchy->descend((string) $subject->type, (string) $subject->ref, $subject->path);

            if ($below === null) {
                $run->unrecognized('import.skip_no_such_place', ['label' => $subject->label, 'provider' => (string) $subject->provider, 'type' => (string) $subject->type, 'ref' => (string) $subject->ref]);

                return null;
            }

            return $this->resolve($run, $below->type, (string) $subject->provider, $below->ref, $subject->label);
        }

        if ($subject->isDirect()) {
            return $this->resolve($run, (string) $subject->type, (string) $subject->provider, (string) $subject->ref, $subject->label, $subject->sourceId);
        }

        // Not direct, so external: a kind always travels with foreign ids.
        $kind = $subject->kind ?? throw new LogicException("{$subject->label}: an external subject without a kind.");

        try {
            $resolved = $run->waitingOutBusy(fn (): ?ResolvedMedia => $this->resolver->resolve(
                $subject->externalIds,
                $kind,
                $run->locale,
                $subject->season,
                $subject->episode,
                $subject->seriesExternalIds,
            ));
        } catch (ExternalServiceException $e) {
            // The provider could not be asked: this entry is lost, not the run.
            $run->notPlaced($subject->label, $e);

            return null;
        }

        if ($resolved === null && $subject->byTitle !== null) {
            try {
                $resolved = $run->waitingOutBusy(fn (): ?ResolvedMedia => $this->titles->match($kind, $subject->byTitle, $run->locale, $subject->season, $subject->episode, $subject->episodeTitle));
            } catch (ExternalServiceException $e) {
                $run->notPlaced($subject->label, $e);

                return null;
            }

            if ($resolved !== null) {
                $run->matchedByTitle("{$resolved->type}:{$resolved->ref}");
            }
        }

        if ($resolved === null) {
            $ids = $this->idList([$subject->externalIds, $subject->seriesExternalIds], $run);

            $subject->byTitle === null
                ? $run->unrecognized('import.skip_no_match', ['label' => $subject->label, 'ids' => $ids])
                : $run->unrecognized('import.skip_no_match_nor_by_name', ['label' => $subject->label, 'ids' => $ids]);

            return null;
        }

        return $this->resolve($run, $resolved->type, $this->types->get($resolved->type)->provider, $resolved->ref, $subject->label, $resolved->sourceId);
    }

    public function episode(ImportRun $run, EpisodeRunRow $row, int $number): ?MediaItem
    {
        try {
            $resolved = $run->waitingOutBusy(fn (): ?ResolvedMedia => $this->resolver->resolve([], MediaKind::Episode, $run->locale, $row->season, $number, $row->seriesExternalIds));
        } catch (ExternalServiceException $e) {
            $run->notPlaced($row->label, $e);

            return null;
        }

        if ($resolved === null) {
            $run->unrecognized('import.skip_no_match', ['label' => $row->label, 'ids' => $this->idList([$row->seriesExternalIds], $run)]);

            return null;
        }

        return $this->resolve($run, $resolved->type, $this->types->get($resolved->type)->provider, $resolved->ref, $row->label);
    }

    /**
     * @param  list<array<string, string>>  $bags
     */
    private function idList(array $bags, ImportRun $run): string
    {
        $ids = [];

        foreach ($bags as $bag) {
            foreach ($bag as $source => $id) {
                if (trim($id) !== '') {
                    $ids[] = "{$source} {$id}";
                }
            }
        }

        return $ids === [] ? __('import.skip_no_ids', [], $run->locale) : implode(', ', $ids);
    }

    /** Count every missing entry, but ask the provider and report the reason once per reference. */
    private function resolve(ImportRun $run, string $type, string $provider, string $ref, string $label, ?string $sourceId = null): ?MediaItem
    {
        $key = json_encode([$provider, $type, $ref, $sourceId], JSON_THROW_ON_ERROR);
        $supported = $this->types->has($type) && $this->types->get($type)->provider === $provider;

        if (isset($this->unplaced[$key])) {
            $run->missedAgain($this->unplaced[$key]);

            return null;
        }

        if (! $supported) {
            $run->skip('import.skip_no_provider', ['label' => $label, 'provider' => $provider, 'type' => $type]);
            $this->unplaced[$key] = false;

            return null;
        }

        if (isset($this->resolved[$key])) {
            return $this->resolved[$key];
        }

        try {
            $item = $this->types->isIssue($type)
                ? $this->issue($run, $type, $provider, $ref, $label, $sourceId)
                : $run->waitingOutBusy(fn (): MediaItem => $this->persist->persist($type, $ref, $run->locale, $sourceId));
            if ($item === null) {
                return null;
            }
            // A withdrawn part's local row number can refer to a different
            // episode on the instance receiving a backup.
            if ($item->parent_id !== null && $item->gone_at !== null && $sourceId === null) {
                $run->unrecognized('import.skip_no_match', ['label' => $label, 'ids' => $ref]);
                $this->unplaced[$key] = true;

                return null;
            }

            return $this->resolved[$key] = $this->withParents($item);
        } catch (ExternalServiceException $e) {
            $run->notPlaced($label, $e);
            $this->unplaced[$key] = $e instanceof NotFoundAtService;

            return null;
        }
    }

    /** A missing issue can still identify its series without supplying a printed number. */
    public function issueSeries(ImportRun $run, MediaSubject $subject): ?MediaItem
    {
        $type = (string) $subject->type;
        $provider = (string) $subject->provider;
        if (! $this->types->isIssue($type) || $this->types->get($type)->provider !== $provider) {
            $run->skip('import.skip_no_provider', ['label' => $subject->label, 'provider' => $provider, 'type' => $type]);

            return null;
        }

        try {
            return $this->parentOfIssue($run, $type, $provider, (string) $subject->ref, $subject->label, $subject->sourceId);
        } catch (ExternalServiceException $e) {
            $run->notPlaced($subject->label, $e);

            return null;
        }
    }

    private function parentOfIssue(ImportRun $run, string $type, string $provider, string $ref, string $label, ?string $sourceId): ?MediaItem
    {
        $catalog = $this->providers->get($provider);
        $parent = $this->types->get($type)->parentType;
        if (! $catalog instanceof SupportsIssues || $parent === null) {
            throw ItemNotFoundException::at($provider, $ref);
        }

        $root = $catalog->issueParent($ref);
        if ($sourceId !== null && $ref !== $root.':'.$sourceId) {
            throw ItemNotFoundException::at($provider, $ref);
        }

        return $this->resolve($run, $parent, $provider, $root, $label);
    }

    /** A backup already knows which issue and when. It never needs a detail request per cover. */
    private function issue(ImportRun $run, string $type, string $provider, string $ref, string $label, ?string $sourceId): ?MediaItem
    {
        $series = $this->parentOfIssue($run, $type, $provider, $ref, $label, $sourceId);
        if ($series === null) {
            return null;
        }

        $issue = $this->findIssue($run, $series, $ref);
        if ($issue === null || ($sourceId !== null && $sourceId !== $issue->source_id)) {
            throw ItemNotFoundException::at($provider, $ref);
        }

        return $issue;
    }

    /** @param list<string> $refs */
    public function issueMapping(ImportRun $run, MediaItem $series, array $refs): ?IssueReadMapping
    {
        if ($refs === []) {
            return new IssueReadMapping([]);
        }

        $catalog = $this->providers->get($series->provider);
        $matched = [];
        $pending = [];
        $unavailable = null;
        foreach (array_unique($refs) as $ref) {
            try {
                $belongs = $catalog instanceof SupportsIssues && $catalog->issueParent($ref) === $series->provider_ref;
            } catch (ItemNotFoundException) {
                $belongs = false;
            }
            if (! $belongs) {
                $run->unrecognized('import.skip_no_match', ['label' => $series->title, 'ids' => $ref]);

                continue;
            }

            try {
                $issue = $this->findIssue($run, $series, $ref);
            } catch (ExternalServiceException $e) {
                $unavailable = $e;
                $pending[] = $ref;

                continue;
            }

            if ($issue === null) {
                $pending[] = $ref;
                $run->unrecognized('import.skip_no_match', ['label' => $series->title, 'ids' => $ref]);
            } else {
                $matched[] = $issue;
            }
        }

        if ($unavailable !== null) {
            if ($matched === []) {
                throw $unavailable;
            }
            $run->notPlaced($series->title, $unavailable);
        }

        return $matched === [] && $pending === [] ? null : new IssueReadMapping($matched, $pending);
    }

    /** A missing identity can be newer than the stored volume even when its local count agrees. */
    private function findIssue(ImportRun $run, MediaItem $series, string $ref): ?MediaItem
    {
        $id = $series->id;
        $this->issues[$id] ??= $this->storedIssues($series);
        if (! isset($this->issues[$id][$ref]->source_id)) {
            $this->refreshIssues($run, $series);
        }

        return $this->issues[$id][$ref] ?? null;
    }

    public function ensureReadingOrder(ImportRun $run, MediaItem $series, int $minimum): void
    {
        $index = $this->issues[$series->id] ??= $this->storedIssues($series);
        $available = array_filter($index, fn (MediaItem $issue): bool => $issue->gone_at === null);
        if (count($available) < $minimum || IssueOrder::complete([$series->id => count($available)]) === []) {
            $this->refreshIssues($run, $series);
        }
    }

    private function refreshIssues(ImportRun $run, MediaItem $series): void
    {
        $id = $series->id;
        if (! isset($this->checked[$id])) {
            try {
                $index = $run->waitingOutBusy(fn () => $this->catalog->index($series));
                // Looking up a missing reference should not rewrite shared
                // titles or retire issues when the index adds no identity.
                $known = [];
                foreach ($this->issues[$id] as $issue) {
                    if ($issue->source_id !== null && $issue->gone_at === null) {
                        $known[$issue->source_id] = true;
                    }
                }
                if (array_any($index, fn (IssueEntry $entry): bool => ! isset($known[$entry->id]))
                    || (count($index) === count($known) && IssueOrder::complete([$id => count($known)]) === [])) {
                    $this->catalog->refresh($series, $index);
                    $this->issues[$id] = $this->storedIssues($series);
                }
                $this->checked[$id] = true;
            } catch (ExternalServiceException $e) {
                $this->checked[$id] = $e;
            }
        }

        $checked = $this->checked[$id];

        if ($checked instanceof ExternalServiceException) {
            throw $checked;
        }
    }

    /** @return array<string, MediaItem> */
    private function storedIssues(MediaItem $series): array
    {
        return $series->children()->where('type', $this->types->get($series->type)->childType)->get()
            ->keyBy(fn (MediaItem $issue): string => $issue->provider_ref)->all();
    }

    /**
     * The item with its chain of parents loaded, each parent read once per
     * run: every episode of a show asks for the same season and show.
     */
    private function withParents(MediaItem $item): MediaItem
    {
        $node = $item;

        while ($node->parent_id !== null && ! $node->relationLoaded('parent')) {
            $parent = $this->parents[$node->parent_id] ??= $node->parent()->firstOrFail();
            $node->setRelation('parent', $parent);
            $node = $parent;
        }

        return $item;
    }

    /**
     * Every position the run placed, whether a row wrote to it or found it
     * written already.
     *
     * @return list<int>
     */
    public function placedIds(): array
    {
        return array_values(array_map(fn (MediaItem $item): int => $item->id, $this->resolved));
    }
}
