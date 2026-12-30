<?php

namespace App\Support;

/**
 * The texts the front speaks, one language at a time, with the fallback
 * language beneath: a text not yet translated reads in it rather than as its
 * key. The browser requests the fallback dictionary separately only if
 * the reader's dictionary could not be loaded.
 */
final class FrontTranslations
{
    /** Hex digits of the fingerprint in a dictionary's address. */
    public const VERSION_LENGTH = 16;

    /** @var array<string, string> locale => the dictionary as JSON */
    private array $json = [];

    public function __construct(private readonly LangFiles $files) {}

    public function url(string $locale): string
    {
        return route('translations', ['locale' => $locale, 'version' => $this->version($locale)], absolute: false);
    }

    /** The dictionary as the front reads it, as JSON. */
    public function json(string $locale): string
    {
        return $this->json[$locale] ??= json_encode(
            [...$this->files->texts(Locales::fallback()), ...$this->files->texts($locale)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * A fingerprint of what the dictionary is made of: the language files and
     * the release that builds them. It moves whenever a text does, so the
     * address carrying it may be kept forever. Read off the files, without
     * building the dictionary, because every page names it.
     */
    public function version(string $locale): string
    {
        $fingerprint = hash('xxh128', config()->string('tracker.version').$this->files->fingerprint(Locales::fallback(), $locale));

        return substr($fingerprint, 0, self::VERSION_LENGTH);
    }
}
