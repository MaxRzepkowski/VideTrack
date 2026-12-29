<?php

namespace App\Actions\Media;

use App\Catalog\IssueCatalog;
use App\Catalog\MediaTypeDefinition;
use App\Catalog\ProviderRegistry;
use App\Catalog\TitleStore;

/** The series index alone cannot refresh the selected issue's credits, cover or dates. */
final readonly class RefreshIssue
{
    public function __construct(
        private ProviderRegistry $providers,
        private TitleStore $titles,
        private IssueCatalog $issues,
    ) {}

    public function execute(MediaTypeDefinition $type, string $ref, string $locale): string
    {
        $summary = $this->providers->forType($type)->details($type->code, $ref, $locale)->summary;
        $stored = $this->titles->stored($type->code, $ref);
        if ($stored !== null && $stored->gone_at === null) {
            $this->issues->updateDetails($stored, $summary);
        }

        return $summary->ref;
    }
}
