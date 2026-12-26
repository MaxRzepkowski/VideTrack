<?php

namespace App\Catalog;

use Closure;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * A question to a provider that may ask to be waited out: slept through in
 * place and asked again for as long as the caller can afford it. What a wait
 * it cannot afford means (a title put off, a run postponed) is the caller's.
 */
final class WaitOutBusy
{
    /**
     * $ask's answer. $ask must bear being repeated from the start.
     *
     * @template T
     *
     * @param  Closure(): T  $ask
     * @param  Closure(ProviderBusy $busy, int $waits): bool  $affords  whether to sleep this wait through, after so many for this question
     * @return T
     *
     * @throws ProviderBusy the wait was not affordable
     * @throws Throwable whatever else $ask throws, untouched
     */
    public static function ask(Closure $ask, Closure $affords): mixed
    {
        for ($waits = 0; ; $waits++) {
            try {
                return $ask();
            } catch (ProviderBusy $e) {
                if (! $affords($e, $waits)) {
                    throw $e;
                }

                Sleep::for($e->retryAfterSeconds)->seconds();
            }
        }
    }
}
