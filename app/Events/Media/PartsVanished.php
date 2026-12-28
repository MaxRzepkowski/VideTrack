<?php

namespace App\Events\Media;

/** A non-empty provider listing omitted these branches of a stored title. */
final readonly class PartsVanished
{
    /**
     * @param  list<int>  $partIds  newly missing branches
     * @param  array<string, list<int>>  $previouslyGone  earlier withdrawals, for cleanup alone
     */
    public function __construct(public array $partIds, public array $previouslyGone = []) {}
}
