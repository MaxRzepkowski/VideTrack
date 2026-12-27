<?php

namespace App\Support;

use stdClass;

/**
 * A map on its way out as JSON. PHP writes an empty array as a list, so an
 * empty map would arrive as `[]` where a client was promised `{}`.
 */
final class JsonMap
{
    /**
     * @template T of array<array-key, mixed>
     *
     * @param  T  $map
     * @return T|stdClass
     */
    public static function of(array $map): array|stdClass
    {
        return $map === [] ? new stdClass : $map;
    }
}
