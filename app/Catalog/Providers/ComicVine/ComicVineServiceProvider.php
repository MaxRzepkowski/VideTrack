<?php

namespace App\Catalog\Providers\ComicVine;

use App\Catalog\Data\DataSourceCredit;
use App\Catalog\DataSources;
use App\Catalog\MediaTypeDefinition;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProgressUnit;
use App\Catalog\ProviderRegistry;
use Illuminate\Support\ServiceProvider;

// The progress unit keeps pre-issue counters readable during upgrades.
final class ComicVineServiceProvider extends ServiceProvider
{
    private const TYPE = 'comic';

    public function register(): void
    {
        $this->app->scoped(ComicVineProvider::class);
        $this->app->scoped(ComicVineClient::class);

        $this->callAfterResolving(MediaTypeRegistry::class, function (MediaTypeRegistry $types): void {
            if ($this->configured()) {
                $types->register(new MediaTypeDefinition(
                    code: self::TYPE,
                    provider: ComicVineProvider::CODE,
                    childType: 'issue',
                    searchable: true,
                    userStatus: true,
                    progressUnit: ProgressUnit::Issues,
                    pluralLabel: 'common.comics',
                    emoji: '💥',
                    color: '#dc2626',
                ));
                $types->register(new MediaTypeDefinition(
                    code: 'issue',
                    provider: ComicVineProvider::CODE,
                    parentType: self::TYPE,
                    playable: true,
                ));
            } else {
                $types->rememberInactiveRoot(self::TYPE);
            }
        });

        $this->callAfterResolving(ProviderRegistry::class, function (ProviderRegistry $providers): void {
            if ($this->configured()) {
                $providers->register(ComicVineProvider::CODE, ComicVineProvider::class);
            }
        });

        $this->callAfterResolving(DataSources::class, function (DataSources $sources): void {
            if ($this->configured()) {
                $sources->credit(new DataSourceCredit('Comic Vine', 'https://comicvine.gamespot.com/', ['app.comic_metadata_and_images_are_provided']));
            }
        });
    }

    private function configured(): bool
    {
        return filled(config('tracker.comicvine.api_key'));
    }
}
