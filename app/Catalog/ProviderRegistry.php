<?php

namespace App\Catalog;

use App\Catalog\Contracts\MetadataProvider;
use App\Support\ServiceRegistry;

/**
 * The metadata providers behind this instance's media types.
 *
 * @extends ServiceRegistry<MetadataProvider>
 */
final class ProviderRegistry extends ServiceRegistry
{
    protected function kind(): string
    {
        return 'metadata provider';
    }

    public function forType(MediaTypeDefinition $definition): MetadataProvider
    {
        return $this->get($definition->provider);
    }

    /**
     * First registered provider implementing a capability interface.
     *
     * @template TCapability of object
     *
     * @param  class-string<TCapability>  $capability
     * @return (MetadataProvider&TCapability)|null
     */
    public function firstSupporting(string $capability): ?MetadataProvider
    {
        foreach ($this->codesImplementing($capability) as $code) {
            $provider = $this->get($code);

            if ($provider instanceof $capability) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * Every registered provider implementing a capability interface, in
     * registration order, by its code.
     *
     * @template TCapability of object
     *
     * @param  class-string<TCapability>  $capability
     * @return array<string, MetadataProvider&TCapability>
     */
    public function allSupporting(string $capability): array
    {
        $providers = [];

        foreach ($this->codesImplementing($capability) as $code) {
            $provider = $this->get($code);

            if ($provider instanceof $capability) {
                $providers[$code] = $provider;
            }
        }

        return $providers;
    }
}
