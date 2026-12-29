<?php

namespace App\Actions\Media;

use App\Catalog\Contracts\SupportsIssues;
use App\Catalog\IssueCatalog;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Catalog\TitleStore;
use App\Library\UndatedIssueReads;
use App\Models\MediaItem;
use App\Models\User;

/** An older volume can hold a reading at an issue that has no stored row yet. */
final readonly class PrepareHistoryItem
{
    public function __construct(
        private TitleStore $titles,
        private IssueCatalog $issues,
        private ProviderRegistry $providers,
        private MediaTypeRegistry $types,
    ) {}

    public function execute(User $user, string $type, string $ref): ?MediaItem
    {
        $item = $this->titles->stored($type, $ref);
        $definition = $this->types->get($type);
        $series = $definition->hasIssues() ? $item : null;
        if ($item === null && $definition->parentType !== null && $this->types->isIssue($type)) {
            $provider = $this->providers->forType($definition);
            if ($provider instanceof SupportsIssues) {
                $series = $this->titles->stored($definition->parentType, $provider->issueParent($ref));
            }
        }

        if ($series === null) {
            return $item;
        }
        if (UndatedIssueReads::prefixes($user, [$series->id => 1]) !== []) {
            $this->issues->ensure($series);
        }
        $this->issues->applyKnown($series);

        return $item ?? $this->titles->stored($type, $ref);
    }
}
