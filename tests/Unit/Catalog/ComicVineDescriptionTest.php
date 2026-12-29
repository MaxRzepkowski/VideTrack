<?php

use App\Catalog\Providers\ComicVine\ComicVineDescription;

test('headings, lists and the separate links in a collection row survive in the overview', function () {
    $volume = ComicVineDescription::parse(<<<'HTML'
        <p>Opening.</p>
        <p>Written by <a data-ref-id="4040-1">Writer</a> and illustrated by <a data-ref-id="4040-2">Artist</a>.</p>
        <h4>Publishers</h4><ul><li>Press</li></ul>
        <h3>Collected Editions</h3>
        <h4>Trade Paperback Collections</h4><ul>
            <li>Vol. 1: <a href="/title/4000-20/">Part 1</a> (#1-6, <a href="/special/4000-40/">Special</a>)</li>
            <li>Vol. 2 (#7-8, <a href="/special/4000-41/">Extra</a>)</li>
        </ul>
        <p><strong>Library Collections</strong></p><ul><li><a href="/library/4050-21/">Vol. 1</a></li></ul>
        HTML, extractCreators: true);

    expect($volume->overview)->toBe("Opening.\n\nPublishers\nPress\n\nCollected Editions\n\nTrade Paperback Collections\nVol. 1: Part 1 (#1-6, Special)\nVol. 2 (#7-8, Extra)\n\nLibrary Collections\nVol. 1")
        ->and($volume->extra()['creatorGroups'])->toBe(['Written by' => ['Writer'], 'Illustrated by' => ['Artist']]);
    $parts = $volume->extra()['overviewParts'];
    expect(implode('', array_column($parts, 'text')))->toBe($volume->overview)
        ->and(array_values(array_filter(array_column($parts, 'issueId'))))->toBe(['20', '40', '41'])
        ->and(array_values(array_filter(array_column($parts, 'comicRef'))))->toBe(['21'])
        ->and(array_values(array_filter(array_column($parts, 'heading'))))->toBe([4, 3, 4, 4]);
});

test('a mention of the creators inside a longer paragraph stays in place', function () {
    $volume = ComicVineDescription::parse('<p>Written by <a data-ref-id="4040-1">A</a> and illustrated by <a data-ref-id="4040-2">B</a>. A sequel.</p>', true);
    expect($volume->overview)->toBe('Written by A and illustrated by B. A sequel.')
        ->and($volume->extra())->toBe([]);
});

test('a creator role can span two named eras and preserves the ranges', function () {
    $volume = ComicVineDescription::parse(<<<'HTML'
        <p>Story.</p><h4>Writers:</h4><p><strong>Early</strong></p><ul><li>A #1-4</li></ul>
        <p><b>Late</b></p><ul><li><a data-ref-id="4040-7">B</a> #5-6</li></ul><p>Artist:</p><ul><li>C</li></ul>
        HTML, true);
    expect($volume->extra()['creatorGroups'])->toBe(['Writers – Early' => ['A #1-4'], 'Writers – Late' => ['B #5-6'], 'Artist' => ['C']])
        ->and($volume->overview)->toBe('Story.');
});

test('unsupported and conflicting links keep the label alone and never pass provider markup through', function () {
    $description = ComicVineDescription::parse(<<<'HTML'
        <a href="https://other.test/x/4050-3/">Other</a>
        <a href="/x/4050-4/" data-ref-id="4050-3">Conflict</a>
        <a href="/a/4005-23/">Character</a>
        <a href="javascript:void(0)" data-ref-id="4000-44">Bad</a>
        <a href="https://comicvine.gamespot.com/x/4000-30/">Valid</a>
        <a data-ref-id="4050-11">Series</a>
        HTML);
    $parts = $description->extra()['overviewParts'];
    expect($description->overview)->toBe('Other Conflict Character Bad Valid Series')
        ->and(array_values(array_filter(array_column($parts, 'issueId'))))->toBe(['30'])
        ->and(array_values(array_filter(array_column($parts, 'comicRef'))))->toBe(['11']);
});

test('prose, line breaks and tables stay readable without creating unnecessary runs', function () {
    expect(ComicVineDescription::parse(null)->overview)->toBeNull()
        ->and(ComicVineDescription::parse("One\nTwo")->overview)->toBe("One\nTwo");
    $description = ComicVineDescription::parse('<p>Łódź &amp; Oslo<br>Two</p><script>hidden</script><figure>ad</figure><table><tr><th>A</th><td>B</td></tr></table>');
    expect($description->overview)->toBe("Łódź & Oslo\nTwo\n\nA B")
        ->and($description->extra())->toBe([]);
});

test('a profile preserves sections and local links and extracts only gallery photos from the catalog', function () {
    $article = ComicVineDescription::article(<<<'HTML'
        <p>Intro</p><h2><strong>Origin</strong></h2>
        <p>Met <a href="/hero/4005-7/">Echo</a>.</p>
        <figure><img src="https://other.test/x.jpg"></figure>
        <figure><img src="small.jpg" srcset="https://comicvine.gamespot.com/a/uploads/original/x.jpg 800w"></figure>
        <figure><img src="https://comicvine.gamespot.com/a/uploads/original/x.jpg"></figure>
        <h2>Creation</h2><p>Story.</p><script>hidden</script>
        HTML);
    expect(array_keys($article['sections']))->toBe(['', 'Origin', 'Creation'])
        ->and($article['sections']['Origin'][1]->characterRef)->toBe('7')
        ->and($article['sections']['Creation'][0]->text)->toBe('Story.')
        ->and($article['photos'])->toBe(['https://comicvine.gamespot.com/a/uploads/original/x.jpg'])
        ->and($article['illustrations']['Origin'])->toBe('https://comicvine.gamespot.com/a/uploads/original/x.jpg')
        ->and(ComicVineDescription::article(null))->toBe(['sections' => [], 'photos' => [], 'illustrations' => []]);
});

test('a standalone writer credit and a separate artist list both reach the series credits', function () {
    $html = <<<'HTML'
        <p>Opening.</p>
        <p>Written by <a data-ref-id="4040-1">First Writer</a>.</p>
        <p>Illustrated by</p>
        <ul><li><a data-ref-id="4040-2">First Artist</a> #1-6</li><li>Second Artist #7</li></ul>
        <p>Collected editions</p>
        HTML;
    $volume = ComicVineDescription::parse($html, true);
    expect($volume->extra()['creatorGroups'])->toBe([
        'Written by' => ['First Writer'],
        'Illustrated by' => ['First Artist #1-6', 'Second Artist #7'],
    ])->and($volume->overview)->toBe("Opening.\n\nCollected editions")
        ->and(ComicVineDescription::parse($html)->overview)->toContain('Written by First Writer.');
});

test('standalone credits do not swallow nearby prose or a link to a character', function () {
    $volume = ComicVineDescription::parse(<<<'HTML'
        <p>Written by <a data-ref-id="4040-1">Writer</a>. A sequel.</p>
        <p>Written by <a data-ref-id="4005-2">Hero</a>.</p>
        <p><b>Art by:</b> <a data-ref-id="4040-3">Artist Jr.</a></p>
        HTML, true);
    expect($volume->extra()['creatorGroups'])->toBe(['Art by' => ['Artist Jr.']])
        ->and($volume->overview)->toBe("Written by Writer. A sequel.\n\nWritten by Hero.");
});
