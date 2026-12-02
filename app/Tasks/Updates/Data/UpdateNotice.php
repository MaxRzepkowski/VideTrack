<?php

namespace App\Tasks\Updates\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A release newer than the running version, and the page that tells what it brings. */
#[TypeScript]
final readonly class UpdateNotice
{
    public function __construct(
        public string $version,
        public string $url,
    ) {}
}
