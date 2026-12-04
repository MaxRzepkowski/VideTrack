<?php

use App\Support\LangCheck;
use App\Support\LangFiles;
use App\Support\TranslationProgress;

/**
 * A throwaway lang directory and source tree.
 *
 * @param  array<string, string>  $files  relative path => contents
 */
function langFixture(array $files): string
{
    $root = scratchDirectory('lang-check-');

    foreach ($files as $path => $contents) {
        $dir = dirname("{$root}/{$path}");
        is_dir($dir) || mkdir($dir, 0777, true);
        file_put_contents("{$root}/{$path}", $contents);
    }

    return $root;
}

function langCheck(string $root): LangCheck
{
    return new LangCheck(new LangFiles("{$root}/lang"), 'en', ["{$root}/src"]);
}

function translationProgress(string $root): TranslationProgress
{
    return new TranslationProgress(new LangFiles("{$root}/lang"), 'en');
}

/**
 * English and Polish with three fruits, German with two of them, and the
 * German record of what its texts were translated from.
 *
 * @param  array<string, string>  $translatedFrom  key => fingerprint of its English
 */
function fruitLanguages(array $translatedFrom): string
{
    return langFixture([
        'lang/en/media.php' => "<?php return ['apple' => 'Apple', 'pear' => 'Pear', 'plum' => 'Plum'];",
        'lang/pl/media.php' => "<?php return ['apple' => 'Jabłko', 'pear' => 'Gruszka', 'plum' => 'Śliwka'];",
        'lang/de/media.php' => "<?php return ['apple' => 'Apfel', 'pear' => 'Birnen'];",
        'lang/de/translated-from.json' => json_encode((object) $translatedFrom),
        'src/Page.vue' => "{{ trans('media.apple') }} {{ trans('media.pear') }} {{ trans('media.plum') }}",
    ]);
}
