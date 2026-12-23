<?php

namespace Tests\Fixtures\WireShapes\Joined;

use JsonSerializable;
use Tests\Fixtures\WireShapes\Described\Card;

/**
 * @phpstan-import-type Bag from Card
 */
final readonly class Framed implements JsonSerializable
{
    /**
     * @return Bag&array{frame: string}
     */
    public function jsonSerialize(): array
    {
        return ['frame' => 'gold'];
    }

    /**
     * @return array{frame: Nowhere}
     */
    public function lost(): array
    {
        return ['frame' => 'gold'];
    }
}
