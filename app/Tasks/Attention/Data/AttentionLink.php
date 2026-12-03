<?php

namespace App\Tasks\Attention\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A page that tells the admin more about an item, and the words its link reads. */
#[TypeScript]
final readonly class AttentionLink
{
    public function __construct(
        public string $label,
        public string $url,
    ) {}
}
