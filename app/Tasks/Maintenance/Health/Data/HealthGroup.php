<?php

namespace App\Tasks\Maintenance\Health\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A part of the weekly report under its heading: the storage, the catalogue, the tasks, the clean-ups. */
#[TypeScript]
final readonly class HealthGroup
{
    /**
     * @param  list<HealthRow>  $rows
     */
    public function __construct(
        public string $title,
        public array $rows,
    ) {}
}
