<?php

namespace App\Actions\Media;

use App\Catalog\Contracts\SupportsIssues;
use App\Catalog\Data\IssueUpdate;
use App\Catalog\Data\TitleDetails;
use App\Catalog\MediaTypeDefinition;
use App\Catalog\ProviderRegistry;
use App\Catalog\TitleStore;
use App\Http\Data\IssueRange;
use LogicException;

final readonly class RefreshComic
{
    public function __construct(
        private ProviderRegistry $providers,
        private ResolveIssuePage $issues,
        private TitleStore $titles,
        private RefreshTitle $refresh,
    ) {}

    /** @param array{page: int, number: string, id: string} $query */
    public function execute(MediaTypeDefinition $type, string $ref, string $locale, array $query): IssueRange
    {
        $provider = $this->providers->forType($type);
        if (! $provider instanceof SupportsIssues) {
            throw new LogicException('A series requires a provider with an issue index.');
        }
        $title = new TitleDetails($provider->details($type->code, $ref, $locale));
        $range = $this->issues->execute($provider, $title, ...$query);
        $stored = $this->titles->stored($type->code, $ref);
        if ($stored === null) {
            $this->titles->persist($type->code, $ref, $locale);
        } else {
            // The visible gallery spent the second request. Other additions
            // stay pending until the next catalog pass.
            $this->refresh->execute($stored, $locale, new IssueUpdate($provider->datedIndex($ref)));
        }

        return $range;
    }
}
