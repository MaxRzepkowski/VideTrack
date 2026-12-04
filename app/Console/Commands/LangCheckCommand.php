<?php

namespace App\Console\Commands;

use App\Support\LangCheck;
use App\Support\TranslationProgress;
use Illuminate\Console\Command;

final class LangCheckCommand extends Command
{
    protected $signature = 'lang:check';

    protected $description = 'Check the translations: the same keys in the complete locales, every key the code names exists, no key of ours goes unused, and what the other locales translate fits its source';

    public function handle(LangCheck $check, TranslationProgress $progress): int
    {
        $problems = $check->problems();

        foreach ($problems as $problem) {
            $this->line($problem);
        }

        // A language that may lag behind says how far it is, without failing.
        foreach ($progress->coverage() as $locale => ['translated' => $translated, 'total' => $total, 'outdated' => $outdated]) {
            $this->line($outdated === 0
                ? "{$locale}: {$translated} of {$total} texts translated"
                : "{$locale}: {$translated} of {$total} texts translated, {$outdated} from an older source (lang:pending {$locale})");
        }

        if ($problems !== []) {
            $this->error(count($problems).' translation problem(s).');

            return self::FAILURE;
        }

        $this->info('Translations are in order.');

        return self::SUCCESS;
    }
}
