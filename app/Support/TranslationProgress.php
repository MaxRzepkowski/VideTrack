<?php

namespace App\Support;

/**
 * How far each language that may lag behind is translated. Such a language
 * keeps a record of the source text each of its texts was translated from
 * ({@see LangFiles::translatedFrom()}), so a text whose source changed since
 * is told apart from one that is up to date: both what it lacks and what it
 * translated from an older source are pending. Translating them and then
 * recording the source they have now ({@see translatedFromNow()}) brings the
 * language up to date.
 */
final readonly class TranslationProgress
{
    /**
     * @param  string  $sourceLocale  the language every text is written in first
     */
    public function __construct(
        private LangFiles $files,
        private string $sourceLocale,
    ) {}

    /** @return list<string> */
    public function laggingLocales(): array
    {
        return array_values(array_diff($this->files->locales(), LangCheck::COMPLETE_LOCALES));
    }

    /**
     * @return array<string, array{translated: int, total: int, outdated: int}>
     */
    public function coverage(): array
    {
        $source = $this->files->texts($this->sourceLocale);
        $coverage = [];

        foreach ($this->laggingLocales() as $locale) {
            $coverage[$locale] = [
                'translated' => count(array_intersect_key($this->files->texts($locale), $source)),
                'total' => count($source),
                'outdated' => count($this->outdated($locale)),
            ];
        }

        return $coverage;
    }

    /**
     * What a language still has to translate, in source order: texts it
     * lacks, and texts whose source changed after they were translated (or
     * that nobody recorded a source for).
     *
     * @return array<string, string> key => the source text
     */
    public function pending(string $locale): array
    {
        $translated = $this->files->texts($locale);
        $outdated = $this->outdated($locale);

        return array_filter(
            $this->files->texts($this->sourceLocale),
            fn (string $key): bool => ! isset($translated[$key]) || isset($outdated[$key]),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Of these keys, the ones a language cannot be recorded as translating:
     * not a source text, or not translated in it.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public function untranslated(string $locale, array $keys): array
    {
        $translated = array_intersect_key($this->files->texts($locale), $this->files->texts($this->sourceLocale));

        return array_values(array_filter($keys, fn (string $key): bool => ! isset($translated[$key])));
    }

    /**
     * The language's record of sources once these keys count as translated
     * from the source text they have now. A record of a text the language no
     * longer translates is left out.
     *
     * @param  list<string>  $keys  keys the language translates ({@see untranslated()})
     * @return array<string, string> key => fingerprint of its source
     */
    public function translatedFromNow(string $locale, array $keys): array
    {
        $source = $this->files->texts($this->sourceLocale);
        $translated = array_intersect_key($this->files->texts($locale), $source);
        $record = array_intersect_key($this->files->translatedFrom($locale), $translated);

        foreach (array_intersect_key($source, $translated, array_flip($keys)) as $key => $text) {
            $record[$key] = LangFiles::fingerprintOf($text);
        }

        return $record;
    }

    /**
     * Texts a language translates whose source is not the one recorded for it.
     *
     * @return array<string, true>
     */
    private function outdated(string $locale): array
    {
        $source = $this->files->texts($this->sourceLocale);
        $record = $this->files->translatedFrom($locale);
        $outdated = [];

        foreach (array_keys(array_intersect_key($this->files->texts($locale), $source)) as $key) {
            if (($record[$key] ?? null) !== LangFiles::fingerprintOf($source[$key])) {
                $outdated[$key] = true;
            }
        }

        return $outdated;
    }
}
