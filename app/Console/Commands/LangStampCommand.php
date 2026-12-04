<?php

namespace App\Console\Commands;

use App\Support\LangFiles;
use App\Support\TranslationProgress;
use Illuminate\Console\Command;

/**
 * Records that a language's texts were translated from the English they have
 * now, so `lang:check` stops counting them as made from an older source. Run
 * it after translating: for the keys translated, or with --all after going
 * through everything `lang:pending` listed.
 */
final class LangStampCommand extends Command
{
    protected $signature = 'lang:stamp
        {locale : a language that may lag behind, like de}
        {keys?* : the keys translated}
        {--all : every text the language translates}';

    protected $description = 'Record that a language\'s texts were translated from the English they have now';

    public function handle(TranslationProgress $progress, LangFiles $files): int
    {
        $locale = $this->argument('locale');

        if (! in_array($locale, $progress->laggingLocales(), true)) {
            $this->error("\"{$locale}\" is not a language that may lag behind: ".implode(', ', $progress->laggingLocales()));

            return self::FAILURE;
        }

        $named = array_values($this->argument('keys'));

        if ($this->option('all') === ($named !== [])) {
            $this->error('Name the keys translated, or pass --all.');

            return self::FAILURE;
        }

        $keys = $this->option('all') ? array_keys($files->texts($locale)) : $named;
        // A key mistyped or not translated yet would stamp nothing, and look done.
        $untranslated = $this->option('all') ? [] : $progress->untranslated($locale, $keys);

        if ($untranslated !== []) {
            $this->error("Not translated in {$locale}, or not an English text: ".implode(', ', $untranslated));

            return self::FAILURE;
        }

        $files->recordTranslatedFrom($locale, $progress->translatedFromNow($locale, $keys));
        $this->info(count($progress->pending($locale))." text(s) still pending in {$locale}.");

        return self::SUCCESS;
    }
}
