<?php

namespace App\Events\Media;

/** A non-empty provider listing omitted these branches of a stored title. */
final readonly class PartsVanished
{
    /** @param  list<int>  $partIds  the topmost missing part of each branch */
    public function __construct(public array $partIds) {}
}
