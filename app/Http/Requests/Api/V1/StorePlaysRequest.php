<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsAmount;
use App\Library\AttemptPolicy;
use App\Library\EarlierParts;
use App\Library\WatchedAt;

class StorePlaysRequest extends MediaRequest
{
    use ReadsAmount;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $series = $this->hasIssues();
        $issue = $this->isIssue();
        $reading = $series || $issue;

        return [
            // 'now' | 'release' (each play stamped with the item's own
            // release date) | 'unknown' (kept without a date) | explicit
            // date, optionally with time, not in the future.
            'watched_at' => ['required', 'string', $this->timestampRule()],
            // Real cost of the completion in the type's progress unit
            // (games: minutes played); ignored for types without one.
            'amount' => $reading ? ['prohibited'] : $this->amountRule(),
            // Keep a latest dropped attempt as its own history entry instead
            // of completing it in place (games: separate playthroughs).
            'new_attempt' => ['sometimes', 'boolean'],
            // When replacing a dropped attempt without an explicit total:
            // keep the hours its drop froze, or start fresh.
            'merge_hours' => ['sometimes', 'boolean'],
            // Containers only: mark the one episode the container stands at
            // instead of every episode under it. Which episode that is gets resolved
            // server-side — the client knows the show it clicked, not its tree.
            'next_episode' => ['sometimes', 'boolean', ...($reading ? ['prohibited'] : [])],
            // Episodes only: as the first entry in its show, it takes the aired
            // ones before it along, each dated by `watched_at`. Later entries
            // leave the gaps alone.
            'mark_earlier' => ['sometimes', 'boolean', ...($this->isEpisode() ? [] : ['prohibited'])],
            'ask_earlier' => ['sometimes', 'boolean', $issue ? 'prohibits:drop_earlier' : 'prohibited'],
            'drop_earlier' => ['sometimes', 'integer', 'min:1', $issue ? 'prohibits:ask_earlier' : 'prohibited'],
            'all_issues' => ['sometimes', 'boolean', 'accepted', $series ? 'prohibits:next_issue,next_episode,amount' : 'prohibited'],
            'next_issue' => ['sometimes', 'boolean', 'accepted', $series ? 'prohibits:next_episode,amount' : 'prohibited'],
        ];
    }

    public function nextEpisode(): bool
    {
        return $this->boolean('next_episode');
    }

    /** What the completion does with a dropped attempt it follows. */
    public function attemptPolicy(): AttemptPolicy
    {
        return match (true) {
            $this->boolean('new_attempt') => AttemptPolicy::NewAttempt,
            $this->boolean('merge_hours', true) => AttemptPolicy::ReopenDropped,
            default => AttemptPolicy::ReopenFresh,
        };
    }

    /** What becomes of the parts before the one marked. */
    public function earlierParts(): EarlierParts
    {
        return match (true) {
            $this->boolean('mark_earlier') => EarlierParts::mark(),
            $this->filled('drop_earlier') => EarlierParts::skip($this->integer('drop_earlier')),
            default => EarlierParts::leave(),
        };
    }

    public function watchedAt(): WatchedAt
    {
        return $this->viewingMoment((string) $this->string('watched_at'));
    }
}
