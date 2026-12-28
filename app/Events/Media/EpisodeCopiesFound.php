<?php

namespace App\Events\Media;

/** Both editions were listed together before the original disappeared. */
final readonly class EpisodeCopiesFound
{
    /** @param  array<int, int>  $copies  original episode id to replacement id */
    public function __construct(public array $copies) {}
}
