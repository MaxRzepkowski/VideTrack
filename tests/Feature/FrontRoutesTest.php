<?php

use App\Catalog\Creators\CreatorKind;
use App\Catalog\MediaTypeRegistry;
use App\Http\TitlePages;
use Tighten\Ziggy\Ziggy;

/*
 * The front names routes as strings (Ziggy's `route('…')`), and nothing in
 * vue-tsc checks them: a renamed or removed route only fails in the browser.
 * Every name the front spells must be in the route map the page carries, so a
 * route kept out of the map fails here too. A template
 * (`ui.${resource}.follow.update`) is spelled with each value it can take.
 */

/**
 * The values each template's placeholder can take, a closed set by nature.
 *
 * @return array<string, list<string>>
 */
function routeTemplates(): array
{
    $studios = [CreatorKind::Company->value, CreatorKind::Network->value];
    $creators = [CreatorKind::Person->value, ...$studios];
    $resources = creatorResources();

    return [
        '${props.kind}.credits' => $studios,
        '${kind}.refresh' => $creators,
        'ui.${RESOURCE[creator.kind]}.follow.update' => $resources,
        'ui.${RESOURCE[creator.kind]}.lists.update' => $resources,
        'ui.${RESOURCE[creator.kind]}.lists.attach' => $resources,
        'ui.${RESOURCE[creator.kind]}.lists.show' => $resources,
        // Only a type the server says has a page of its own is spelled this way.
        '${media.type}.details' => array_values(array_filter(app(MediaTypeRegistry::class)->rootCodes(), TitlePages::hasOwnPage(...))),
    ];
}

/**
 * How API v1 names each kind of creator in its paths, read where the front says it.
 *
 * @return list<string>
 */
function creatorResources(): array
{
    $source = (string) file_get_contents(resource_path('js/composables/useCreatorActions.ts'));
    preg_match('/const RESOURCE\b[^{]*\{([^}]*)\}/', $source, $map);
    preg_match_all("/:\s*'([^']+)'/", $map[1] ?? '', $values);

    return $values[1];
}

/** @return array<string, string> repo-relative path => contents of the front's own code */
function frontSources(): array
{
    $root = dirname(__DIR__, 2);
    $sources = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/resources/js", FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        $path = substr($file->getPathname(), strlen("{$root}/"));

        if (in_array($file->getExtension(), ['ts', 'vue'], true) && ! str_ends_with($path, '.test.ts') && ! str_starts_with($path, 'resources/js/test/')) {
            $sources[$path] = (string) file_get_contents($file->getPathname());
        }
    }

    return $sources;
}

test('every route the front names exists', function () {
    $carried = array_keys((new Ziggy)->toArray()['routes']);
    $templates = routeTemplates();
    $missing = [];
    $spelled = [];

    foreach (frontSources() as $path => $source) {
        // A route of the page's own API is named to a helper as often as to route().
        preg_match_all("/'(ui\.[a-z0-9.-]+)'/", $source, $handed);

        foreach (array_diff($handed[1], $carried) as $unknown) {
            $missing[] = "{$path}: {$unknown}";
        }

        // `route('…')` calls, and the navigation tree's `route: '…'` entries. A
        // template may hold the other quotes inside its placeholders.
        preg_match_all('/\broute(?:\(\s*|:\s*)(?|([\'"])([^\'"`]+)\1|(`)([^`]+)`)/', $source, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $quote, $name]) {
            if ($quote !== '`' || ! str_contains($name, '${')) {
                $names = [$name];
            } elseif (isset($templates[$name])) {
                $names = array_map(fn (string $value): string => (string) preg_replace('/\$\{[^}]*\}/', $value, $name), $templates[$name]);
                $spelled[] = $name;
            } else {
                $names = ["{$name} (say in routeTemplates() what it can take)"];
            }

            foreach (array_diff($names, $carried) as $unknown) {
                $missing[] = "{$path}: {$unknown}";
            }
        }
    }

    expect($templates)->each->not->toBeEmpty()
        ->and($missing)->toBe([])
        ->and(array_diff(array_keys($templates), $spelled))->toBe([]);
});
