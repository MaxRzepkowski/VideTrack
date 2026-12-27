<?php

namespace App\Catalog;

use Carbon\CarbonImmutable;
use Closure;
use Throwable;

/**
 * Within one run that asks providers item by item, the ones left alone: a
 * provider turning the instance's key away is asked no more this run, one
 * that asked to be waited out not before the moment it named. The run says so
 * once per provider instead of once per item. Waits are slept through in
 * place while the run's patience lasts; an outage stops nobody, it may pass
 * mid-run.
 */
final class ProviderTurns
{
    /** Waits slept through for one question; a service that keeps asking for more is left alone. */
    public const MOST_WAITS = 5;

    /** @var array<string, int> provider code => items left unasked over a refused key */
    private array $refused = [];

    /** @var array<string, CarbonImmutable> provider code => when it may be asked again */
    private array $busyUntil = [];

    /**
     * @param  int  $patienceSeconds  how long the run may sleep in all, whoever asks for it: it holds
     *                                the queue's worker meanwhile, and has to end within its timeout
     */
    public function __construct(private readonly ProviderHealth $health, private int $patienceSeconds) {}

    /**
     * Whether to leave the item to $provider unasked, counted for a refused
     * key. A provider seen refusing stays refused for the run, without asking
     * the cache again; one still answering is looked up each time, since its
     * key may be refused mid-run.
     */
    public function skips(string $provider): bool
    {
        if (isset($this->refused[$provider]) || $this->health->of($provider)->state === ProviderState::KeyRejected) {
            $this->refused[$provider] = ($this->refused[$provider] ?? 0) + 1;

            return true;
        }

        return isset($this->busyUntil[$provider]) && now()->lessThan($this->busyUntil[$provider]);
    }

    /**
     * $ask's answer, asked again after a wait the run has the patience for.
     * $ask must bear being repeated from the start.
     *
     * @template T
     *
     * @param  Closure(): T  $ask
     * @return T
     *
     * @throws ProviderBusy the wait is too long for the run, or one too many
     *                      for the question: the provider is left alone until
     *                      it is over, and lines() says so, so the caller has
     *                      nothing to note
     * @throws Throwable whatever else $ask throws, untouched
     */
    public function ask(string $provider, Closure $ask): mixed
    {
        try {
            return WaitOutBusy::ask($ask, $this->spendPatience(...));
        } catch (ProviderBusy $e) {
            $this->busyUntil[$provider] = now()->toImmutable()->addSeconds($e->retryAfterSeconds);

            throw $e;
        }
    }

    /**
     * One line per provider and reason for leaving it unasked, for the run's errors.
     *
     * @return list<string>
     */
    public function lines(ProviderRegistry $providers): array
    {
        $lines = [];

        foreach ($this->refused as $provider => $count) {
            $lines[] = __('tasks.left_unasked_key_refused', ['provider' => $providers->serviceName($provider), 'count' => $count]);
        }

        foreach (array_keys($this->busyUntil) as $provider) {
            $lines[] = __('tasks.provider_busy_rest_next_run', ['provider' => $providers->serviceName($provider)]);
        }

        return $lines;
    }

    private function spendPatience(ProviderBusy $busy, int $waits): bool
    {
        if ($waits >= self::MOST_WAITS || $busy->retryAfterSeconds > $this->patienceSeconds) {
            return false;
        }

        $this->patienceSeconds -= $busy->retryAfterSeconds;

        return true;
    }
}
