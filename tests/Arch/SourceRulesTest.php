<?php

/*
 * The code rules that live in its text rather than in its dependencies, so
 * `arch()` cannot see them. Each exception says why it is
 * there; the lists only shrink.
 */

/** @return array<string, string> repo-relative path => contents, for every PHP file under app/ */
function appSources(): array
{
    static $sources = null;

    if ($sources !== null) {
        return $sources;
    }

    $root = dirname(__DIR__, 2);
    $sources = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/app", FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() === 'php') {
            $sources[substr($file->getPathname(), strlen("{$root}/"))] = (string) file_get_contents($file->getPathname());
        }
    }

    ksort($sources);

    return $sources;
}

/** @return array<string, string> the same files without their comments, which may name what the code may not */
function appCode(): array
{
    static $code = null;

    return $code ??= array_map(fn (string $source): string => implode('', array_map(
        fn (PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text,
        PhpToken::tokenize($source),
    )), appSources());
}

/**
 * Files where a pattern matches, outside the given path prefixes and files.
 *
 * @param  list<string>  $allowed  path prefixes or exact paths
 * @return list<string>
 */
function filesMatching(string $pattern, array $allowed = []): array
{
    $hits = [];

    foreach (appCode() as $path => $contents) {
        foreach ($allowed as $prefix) {
            if (str_starts_with($path, $prefix)) {
                continue 2;
            }
        }

        if (preg_match($pattern, $contents) === 1) {
            $hits[] = $path;
        }
    }

    return $hits;
}

test('HTTP to outside services goes through a *Client', function () {
    $offenders = array_filter(
        filesMatching('/\bHttp::|use Illuminate\\\\Support\\\\Facades\\\\Http;/', [
            'app/Catalog/Providers/Concerns/SendsHttpRequests.php',
        ]),
        fn (string $path): bool => ! str_ends_with($path, 'Client.php'),
    );

    expect(array_values($offenders))->toBe([]);
});

test('a controller writes nothing itself: a change goes through an action', function () {
    // By the method's name, whatever it is called on: an action has one public method, execute().
    $writes = implode('|', [
        'save', 'saveMany', 'saveQuietly', 'update', 'updateQuietly', 'updateOrCreate', 'updateOrInsert', 'delete', 'deleteQuietly', 'forceDelete',
        'destroy', 'truncate', 'restore', 'create', 'createMany', 'createOrFirst', 'forceCreate', 'firstOrCreate', 'fill', 'forceFill', 'insert',
        'insertOrIgnore', 'upsert', 'increment', 'decrement', 'touch', 'attach', 'detach', 'sync', 'syncWithoutDetaching', 'toggle', 'createToken', 'markAsRead',
    ]);
    $offenders = array_filter(filesMatching("/(?:->|::)(?:{$writes})\\(/"), fn (string $path): bool => str_starts_with($path, 'app/Http/Controllers/'));

    expect(array_values($offenders))->toBe([]);
});

test('an integration asks a service through ServiceHttpClient', function () {
    // One place for the wait, the instance's User-Agent, which failures are
    // asked again and how a dropped connection or a lingering 429 is told.
    $offenders = array_filter(
        filesMatching('/\bHttp::|->retry\(|withUserAgent\(/', ['app/Integrations/ServiceHttpClient.php']),
        fn (string $path): bool => str_starts_with($path, 'app/Integrations/'),
    );

    expect(array_values($offenders))->toBe([]);
});

test('every request to an outside service names the instance', function () {
    // Some services turn away a bare HTTP library; the ones with a policy ask
    // for a client name and a page about it.
    $builders = array_keys(array_filter(
        appSources(),
        fn (string $contents): bool => preg_match('/\bHttp::|new (?:\\\\?GuzzleHttp\\\\)?Client\(/', $contents) === 1,
    ));
    $nameless = array_filter($builders, fn (string $path): bool => ! str_contains(appSources()[$path], "'tracker.http.user_agent'"));

    $otherNames = [];

    foreach (appSources() as $path => $contents) {
        preg_match_all("/(?:withUserAgent\\(|'User-Agent'\\s*(?:=>|,)\\s*)(.{0,60})/i", $contents, $matches);

        foreach ($matches[1] as $value) {
            // Wikidata asks for a way to reach the operator, so an instance may name itself there apart.
            $allowed = $path === 'app/Catalog/Wikidata/WikidataClient.php' ? 'tracker.wikidata.user_agent' : 'tracker.http.user_agent';

            if (! str_contains($value, "'{$allowed}'")) {
                $otherNames[] = $path;
            }
        }
    }

    expect($builders)->not->toBe([])
        ->and(array_values($nameless))->toBe([])
        ->and($otherNames)->toBe([]);
});

test('provider codes are spoken only by providers, integrations and service providers', function () {
    $codes = implode('|', ['tmdb', 'igdb', 'hardcover', 'mal', 'comicvine', 'tvmaze', 'wikidata', 'justwatch']);

    // A code opening a longer string counts too (a cache key, "tmdb:603").
    expect(filesMatching("/['\"](?:{$codes})\\b/", [
        'app/Catalog/Providers/',
        'app/Catalog/Wikidata/',
        'app/Integrations/',
        'app/Providers/',
    ]))->toBe([]);
});

test('a broad catch reports or rethrows — never a silent line in a summary', function () {
    $silent = [];

    foreach (appSources() as $path => $contents) {
        preg_match_all('/catch \(\\\\?(?:Throwable|Exception)\b[^)]*\)\s*\{/', $contents, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [$catch, $offset]) {
            $depth = 0;
            $body = '';

            for ($i = $offset + strlen($catch) - 1; $i < strlen($contents); $i++) {
                $depth += match ($contents[$i]) {
                    '{' => 1,
                    '}' => -1,
                    default => 0,
                };
                $body .= $contents[$i];

                if ($depth === 0) {
                    break;
                }
            }

            if (! str_contains($body, 'report(') && ! preg_match('/\bthrow\b/', $body)) {
                $silent[] = $path.':'.(substr_count(substr($contents, 0, $offset), "\n") + 1);
            }
        }
    }

    expect($silent)->toBe([]);
});

test('a media event is built by the class of its kind, which keys it', function () {
    expect(filesMatching('/new\\s+(?:\\\\?App\\\\Notifications\\\\)?MediaEventPayload\\(/', [
        'app/Notifications/Events/',
        // Reading a stored one back.
        'app/Notifications/MediaEventPayload.php',
    ]))->toBe([]);
});

test('errors are never silenced with @', function () {
    expect(filesMatching('/(?<![\w\'"])@(\$|[a-z_]+\()/'))->toBe([]);
});

test('the clock is now() and today(), which tests can travel', function () {
    expect(filesMatching('/(?<![\w>:$])(?<!function )(time|date|strtotime|microtime|hrtime)\(|new \\\\?DateTime(Immutable)?\(\)|get(Next|Previous)RunDate\(\)/'))->toBe([]);
});

test('a moment from an epoch is read by Payload, which tells it on the stored clock', function () {
    expect(filesMatching('/createFromTimestamp/', [
        'app/Support/Payload.php',
        // A release day, never a moment: IGDB dates it by midnight UTC.
        'app/Catalog/Providers/Igdb/IgdbPayload.php',
    ]))->toBe([]);
});

test('a client is counted by ClientAddress, which takes an IPv6 network as one', function () {
    expect(filesMatching('/->ip\(\)|::ip\(\)|getClientIps?\(/', [
        'app/Http/ClientAddress.php',
        // Hands the caller's address on to the API v1 request it makes, whose limits read it through ClientAddress.
        'app/Http/Mcp/ApiV1.php',
    ]))->toBe([]);
});

test('the library is written through its actions alone', function () {
    $models = 'Play|Rating|Favorite|Follow|ListItem|MediaUserState|WatchCycle|MediaList|UndoneDrop';
    $writes = 'create|forceCreate|insert|insertOrIgnore|upsert|firstOrCreate|updateOrCreate|update|delete|forceDelete|increment|decrement|createMany';
    $relations = 'plays|ratings|favorites|follows|watchCycles|mediaUserStates|items|lists';

    $offenders = filesMatching(
        "/\\b(?:{$models})::(?:query\\(\\))?[^;]*?->\\s*(?:{$writes})\\(|\\b(?:{$models})::(?:create|insert|upsert|firstOrCreate|updateOrCreate|destroy)\\(|->(?:{$relations})\\(\\)[^;]*?->\\s*(?:{$writes})\\(/s",
        [
            'app/Actions/Library/',
            // The cycle a backfilled entry belongs to, opened for every backfill action alike.
            'app/Library/BackfillRules.php',
            // The entries a list action adds and removes, whoever the list holds.
            'app/Library/ListMembership.php',
            // The bells a followed creator backs, rung and withdrawn by several actions.
            'app/Library/Sponsorships.php',
            // A collection's list belongs to no user: it mirrors the provider.
            'app/Actions/Media/SyncCollectionList.php',
            // A new account starts with its watchlist.
            'app/Actions/Users/CreateAccount.php',
        ],
    );

    expect($offenders)->toBe([]);
});

test('the projection of the library is written by its projector alone', function () {
    $writes = 'create|forceCreate|insert|insertOrIgnore|upsert|firstOrCreate|updateOrCreate|update|delete|forceDelete|increment|decrement|truncate|destroy|updateOrInsert|insertUsing';

    expect(filesMatching("/\\bnew\\s+LibraryEntry\\b|\\bLibraryEntry::[^;]*?(?:{$writes})\\(|\\btable\\(\\s*['\"]library_entries['\"][^;]*?->\\s*(?:{$writes})\\(/s", [
        'app/Library/LibraryProjector.php',
    ]))->toBe([]);
});

test('PHPStan is answered with a typed read, never silenced', function () {
    // A value whose type the analysis cannot see is read through a checked
    // reader (App\Support\Payload, App\Support\Numbers, App\Support\QueryRow),
    // not hidden from it — neither in the code it analyses nor by its configuration.
    $root = dirname(__DIR__, 2);
    $silenced = [];

    foreach (['app', 'config', 'database', 'routes'] as $directory) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}", FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), '@phpstan-ignore')) {
                $silenced[] = substr($file->getPathname(), strlen("{$root}/"));
            }
        }
    }

    expect($silenced)->toBe([])
        ->and((string) file_get_contents("{$root}/phpstan.neon"))->not->toMatch('/ignoreErrors|baseline/i');
});

test('the type of a result is checked, never declared over it', function () {
    // A `@var` over a value is believed, not verified: a wrong one hides the
    // mistake from the analysis. A reader checks the type instead (Payload,
    // Numbers, QueryRow, a request's own method). Only an empty array about
    // to be filled has nothing to check yet.
    $declared = array_keys(array_filter(
        appSources(),
        fn (string $source): bool => preg_match('~/\*\*(?:(?!\*/).)*@var\b(?:(?!\*/).)*\*/\s*(?:(?:return|yield|foreach|if)\b|\$(?!\w+\s*=\s*\[\];))~s', $source) === 1,
    ));

    expect($declared)->toBe([
        // An open bag whose named keys were each checked just above, which the analysis cannot follow.
        'app/Catalog/Data/MediaSummary.php',
        // Known debt: a branch of a title's tree holds branches of its own shape, which an array type cannot say.
        'app/Catalog/TitleStore.php',
    ]);
});

test('PHPStan runs at its top level', function () {
    // Like the coverage floors, the level only goes up: 10 also checks the
    // values nobody typed (a raw row's column, an untyped closure parameter).
    expect((string) file_get_contents(dirname(__DIR__, 2).'/phpstan.neon'))->toMatch('/^\s*level:\s*(10|max)\s*$/m');
});

test('a workflow runs each action at the commit it was pinned to', function () {
    // A tag can be moved to another commit by whoever holds the action's
    // repository; a commit cannot. The comment names the release, so
    // Dependabot moves the commit and the comment together.
    $root = dirname(__DIR__, 2);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/.github", FilesystemIterator::SKIP_DOTS));
    $actions = 0;
    $unpinned = [];

    foreach ($files as $file) {
        if (! in_array($file->getExtension(), ['yml', 'yaml'], true)) {
            continue;
        }

        preg_match_all('/^\s*(?:-\s+)?uses:\s*(\S+)(.*)$/m', (string) file_get_contents($file->getPathname()), $uses, PREG_SET_ORDER);

        foreach ($uses as [, $action, $comment]) {
            $actions++;

            // A local action (./…) is code of this repository, at this commit.
            if (! str_starts_with($action, './') && (preg_match('/@[0-9a-f]{40}$/', $action) !== 1 || preg_match('/^\s+# v?\d+(\.\d+)*$/', $comment) !== 1)) {
                $unpinned[] = substr($file->getPathname(), strlen("{$root}/")).": {$action}{$comment}";
            }
        }
    }

    expect($actions)->toBeGreaterThan(0)
        ->and($unpinned)->toBe([]);
});
