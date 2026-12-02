<?php

namespace App\Tasks\Maintenance\Health\Data;

use App\Tasks\Maintenance\Health\HealthUnit;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One line of the weekly report: what it is, how it stands and by how much that differs from a week before. */
#[TypeScript]
final readonly class HealthRow
{
    public function __construct(
        public string $label,
        public HealthUnit $unit,
        public int $value,
        /** Now less a week before; null when there is nothing a week old to compare with. */
        public ?int $change,
    ) {}
}
