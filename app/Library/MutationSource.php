<?php

namespace App\Library;

use InvalidArgumentException;

/**
 * Where a state mutation came in from: the UI, the REST API, an import job or
 * a scrobble webhook. Carried by every domain event so later consumers
 * (outgoing webhooks, push) can tell a user's click from a bulk import.
 *
 * A class rather than an enum because two of the kinds are parameterized —
 * "import:trakt", "scrobble:jellyfin".
 */
final readonly class MutationSource
{
    /** Concrete sources name themselves in lowercase — "trakt", "jellyfin". */
    private const CODE_FORMAT = '/^[a-z0-9][a-z0-9_-]*$/';

    /** The kind's value rather than the enum: queued events carry this object, and one queued by an older version has to be readable. */
    private string $kind;

    private function __construct(
        MutationKind $kind,
        public ?string $code = null,
    ) {
        $this->kind = $kind->value;
    }

    public static function ui(): self
    {
        return new self(MutationKind::Ui);
    }

    public static function api(): self
    {
        return new self(MutationKind::Api);
    }

    public static function import(string $code): self
    {
        return new self(MutationKind::Import, self::validCode($code));
    }

    public static function scrobble(string $code): self
    {
        return new self(MutationKind::Scrobble, self::validCode($code));
    }

    /**
     * Stable textual form — it lands in logs, job payloads and outgoing
     * webhook bodies, so it is a contract, not a debugging aid.
     */
    public function value(): string
    {
        return $this->code === null ? $this->kind : "{$this->kind}:{$this->code}";
    }

    /**
     * Inverse of value(): rebuilds the source a queued job was handed or a
     * history entry was stamped with.
     */
    public static function fromValue(string $value): self
    {
        [$kind, $code] = array_pad(explode(':', $value, 2), 2, null);
        $kind = MutationKind::tryFrom((string) $kind);

        return match (true) {
            $kind === MutationKind::Ui && $code === null => self::ui(),
            $kind === MutationKind::Api && $code === null => self::api(),
            $kind === MutationKind::Import && $code !== null => self::import($code),
            $kind === MutationKind::Scrobble && $code !== null => self::scrobble($code),
            default => throw new InvalidArgumentException("Unknown mutation source [{$value}]."),
        };
    }

    /**
     * The source a stored or restored value names; null for none, and for one
     * this version cannot read (a newer kind, a hand-edited file) — a history
     * entry outlives the code that stamped it, and is kept without it.
     */
    public static function tryFromValue(?string $value): ?self
    {
        if ($value === null) {
            return null;
        }

        try {
            return self::fromValue($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Kind test, optionally narrowed to one code: is(Import) covers every
     * import, is(Scrobble, 'jellyfin') only that source.
     */
    public function is(MutationKind $kind, ?string $code = null): bool
    {
        return $this->kind === $kind->value && ($code === null || $this->code === $code);
    }

    private static function validCode(string $code): string
    {
        if (preg_match(self::CODE_FORMAT, $code) !== 1) {
            throw new InvalidArgumentException("Invalid mutation source code [{$code}].");
        }

        return $code;
    }
}
