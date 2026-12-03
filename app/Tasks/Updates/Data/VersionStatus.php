<?php

namespace App\Tasks\Updates\Data;

use App\Tasks\Updates\UpdateState;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The version running, and what the last look at its releases found. */
#[TypeScript]
final readonly class VersionStatus
{
    public function __construct(
        public string $version,
        public UpdateState $state,
        /** The newest release, when GitHub named one. */
        public ?string $latest = null,
        /** The page of the newer release, when the instance is behind. */
        public ?string $url = null,
        public ?string $checkedAt = null,
    ) {}
}
