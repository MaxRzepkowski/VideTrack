<?php

namespace App\Console\Commands;

use App\Support\TranslationProgress;
use Illuminate\Console\Command;

/**
 * What a language still has to translate, as JSON a translator works from:
 * the texts it lacks and the ones whose English changed since, each with the
 * English it is to be translated from.
 */
final class LangPendingCommand extends Command
{
    protected $signature = 'lang:pending {locale : a language that may lag behind, like de}';

    protected $description = 'List the texts a language lacks or translated from an older English text, with their English';

    public function handle(TranslationProgress $progress): int
    {
        $locale = $this->argument('locale');

        if (! in_array($locale, $progress->laggingLocales(), true)) {
            $this->error("\"{$locale}\" is not a language that may lag behind: ".implode(', ', $progress->laggingLocales()));

            return self::FAILURE;
        }

        $this->line(json_encode($progress->pending($locale), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
