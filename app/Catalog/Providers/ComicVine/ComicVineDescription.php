<?php

namespace App\Catalog\Providers\ComicVine;

use App\Catalog\Data\ComicTextPart;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/** Keep the plain overview for library and API readers alongside the page's formatted runs. */
final readonly class ComicVineDescription
{
    /**
     * @param  list<ComicTextPart>  $parts
     * @param  array<string, list<string>>  $creators
     */
    private function __construct(
        public ?string $overview,
        private array $parts = [],
        private array $creators = [],
    ) {}

    public static function parse(?string $html, bool $extractCreators = false): self
    {
        if ($html === null || trim($html) === '') {
            return new self(null);
        }
        if (! str_contains($html, '<')) {
            $html = nl2br($html);
        }
        $body = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->body;
        if ($body === null) {
            return new self(null);
        }

        return self::read($body, $extractCreators);
    }

    /** @return array{sections: array<string, list<ComicTextPart>>, photos: list<string>, illustrations: array<string, string>} */
    public static function article(?string $html): array
    {
        $sections = $photos = $illustrations = [];
        if ($html === null || trim($html) === '') {
            return compact('sections', 'photos', 'illustrations');
        }

        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $groups = [];
        $title = '';
        // Moving nodes changes the live child list, so snapshot it first.
        foreach (iterator_to_array($document->body->childNodes ?? []) as $node) {
            if ($node instanceof Element && $node->localName === 'h2') {
                $title = self::label($node);

                continue;
            }
            $groups[$title] ??= $document->createElement('div');
            $groups[$title]->appendChild($node);
        }
        foreach ($groups as $title => $group) {
            foreach ($group->querySelectorAll('figure img[src]') as $image) {
                $source = $image->getAttribute('srcset');
                $url = $source !== null && preg_match('~(?:^|,\s*)(https://comicvine\.gamespot\.com/a/uploads/original/[^,\s]+)\s~', $source, $match)
                    ? $match[1] : $image->getAttribute('src');
                if ($url !== null && str_starts_with($url, 'https://comicvine.gamespot.com/a/uploads/')) {
                    $photos[$url] = $url;
                    $thumbnail = $image->getAttribute('src');
                    if ($thumbnail !== null && str_starts_with($thumbnail, 'https://comicvine.gamespot.com/a/uploads/')) {
                        $illustrations[$title] ??= $thumbnail;
                    }
                }
            }

            $part = self::read($group, false);
            if ($part->overview !== null) {
                $sections[$title] = $part->parts ?: [new ComicTextPart($part->overview)];
            }
        }

        return ['sections' => $sections, 'photos' => array_values($photos), 'illustrations' => $illustrations];
    }

    private static function read(Element $body, bool $extractCreators): self
    {
        $creators = $extractCreators ? self::creators($body) : [];
        $parts = [];
        $breaks = 0;
        $formatted = false;
        foreach (self::runs($body) as $run) {
            if (is_int($run)) {
                $breaks = $run === 0 ? min(2, $breaks + 1) : max($breaks, $run);

                continue;
            }

            $text = $breaks > 0 || $parts === [] ? ltrim($run->text) : $run->text;
            if ($text === '') {
                continue;
            }
            $prefix = $parts === [] ? '' : str_repeat("\n", $breaks);
            $breaks = 0;
            $formatted = $formatted || $run->heading !== null || $run->comicRef !== null || $run->issueId !== null || $run->characterRef !== null;
            $parts[] = new ComicTextPart($prefix.$text, $run->comicRef, $run->issueId, $run->heading, $run->characterRef);
        }

        $overview = trim(implode('', array_column($parts, 'text')));

        return new self($overview === '' ? null : $overview, $formatted ? $parts : [], $creators);
    }

    /** @return array{creatorGroups?: array<string, list<string>>, overviewParts?: list<ComicTextPart>} */
    public function extra(): array
    {
        return array_filter(['creatorGroups' => $this->creators, 'overviewParts' => $this->parts]);
    }

    /** @return array<string, list<string>> */
    private static function creators(Element $body): array
    {
        $credits = self::bylines($body);
        $remove = [];
        $last = $role = null;
        foreach ($body->querySelectorAll('ul, ol') as $list) {
            $heading = $list->previousElementSibling;
            if ($list->parentElement !== $body || $heading === null) {
                continue;
            }
            $parent = $heading->previousElementSibling;
            if (! self::possibleHeading($heading)) {
                continue;
            }
            $title = self::label($heading);
            if (self::creatorHeading($heading)) {
                $role = null;
            } elseif ($heading->localName === 'p' && $heading->querySelector('b, strong') !== null && $parent !== null) {
                // A role can span consecutive lists for different eras.
                if (self::possibleHeading($parent) && self::creatorHeading($parent)) {
                    $role = self::label($parent);
                    $remove[] = $parent;
                } elseif ($role === null || $parent !== $last || $list->querySelector('a[data-ref-id^="4040-"]') === null) {
                    continue;
                }
            } else {
                continue;
            }

            foreach ($list->children as $item) {
                if (($text = self::plain($item)) !== null) {
                    $credits[$role === null ? $title : $role.' – '.$title][] = $text;
                }
            }
            $last = $list;
            array_push($remove, $heading, $list);
        }
        foreach ($remove as $node) {
            $node->remove();
        }

        return $credits;
    }

    /** @return array<string, list<string>> */
    private static function bylines(Element $body): array
    {
        $credits = [];
        foreach ($body->querySelectorAll('p') as $paragraph) {
            if ($paragraph->parentElement !== $body) {
                continue;
            }

            // Only a standalone credit line: a mention in the synopsis
            // must not take the rest of that paragraph with it.
            $people = $paragraph->querySelectorAll('a[data-ref-id^="4040-"]');
            $line = self::label($paragraph);
            if ($people->length === 1) {
                $name = self::plain($people->item(0));
                if ($name !== null && preg_match('/^(written by|illustrated by|art by):? (.+)$/iD', $line, $match)
                    && in_array($match[2], [$name, $name.'.'], true)) {
                    $credits[ucfirst(strtolower($match[1]))][] = $name;
                    $paragraph->remove();
                }

                continue;
            }
            if ($people->length !== 2) {
                continue;
            }
            $writer = self::plain($people->item(0));
            $artist = self::plain($people->item(1));
            if ($writer === null || $artist === null) {
                continue;
            }
            $credit = "Written by {$writer} and illustrated by {$artist}";
            if (strcasecmp($line, $credit) === 0 || strcasecmp($line, $credit.'.') === 0) {
                $credits['Written by'][] = $writer;
                $credits['Illustrated by'][] = $artist;
                $paragraph->remove();
            }
        }

        return $credits;
    }

    private static function plain(?Element $node): ?string
    {
        if ($node === null) {
            return null;
        }
        $text = trim(self::inline($node));

        return $text === '' ? null : $text;
    }

    private static function label(Element $node): string
    {
        return trim(self::inline($node), " :\n\r\t");
    }

    private static function possibleHeading(Element $node): bool
    {
        return in_array($node->localName, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p'], true);
    }

    private static function creatorHeading(Element $node): bool
    {
        return preg_match('/^(written by|writers?|art by|artists?|illustrated by|pencill?ers?|inkers?|colorists?|letterers?|editors?)$/iD', self::label($node)) === 1;
    }

    private static function inline(Node $node): string
    {
        if ($node instanceof Text) {
            return (string) preg_replace('/[\s\x{a0}]+/u', ' ', $node->data);
        }
        $value = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof Element && self::hidden($child)) {
                continue;
            }
            $value .= $child instanceof Element && $child->localName === 'br' ? "\n" : self::inline($child);
        }

        return $value;
    }

    private static function hidden(Element $node): bool
    {
        return in_array($node->localName, ['script', 'style', 'figure', 'template'], true);
    }

    /** @return \Generator<int, ComicTextPart|int> Block spacing coalesces at adjacent boundaries. */
    private static function runs(Node $node, ?int $heading = null): \Generator
    {
        if ($node instanceof Text) {
            yield new ComicTextPart(self::inline($node), heading: $heading);

            return;
        }
        if (! $node instanceof Element || self::hidden($node)) {
            return;
        }
        $tag = $node->localName;
        if ($tag === 'br' || $tag === 'hr') {
            yield 0;

            return;
        }
        if ($tag === 'a') {
            yield self::link($node, $heading);

            return;
        }

        $level = match ($tag) {
            'h1', 'h2', 'h3' => 3,
            'h4', 'h5', 'h6' => 4,
            'p' => $node->childElementCount === 1 && ($bold = $node->querySelector('b,strong')) !== null
                && self::label($bold) === self::label($node) ? 4 : null,
            default => null,
        };
        $spacing = match ($tag) {
            'p', 'blockquote', 'table', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => 2,
            'li', 'ul', 'ol', 'div', 'tr' => 1,
            default => null,
        };
        if ($spacing !== null) {
            yield $spacing;
        }
        foreach ($node->childNodes as $child) {
            yield from self::runs($child, $level ?? $heading);
        }
        if ($spacing !== null) {
            yield $level === null ? $spacing : 1;
        } elseif ($tag === 'td' || $tag === 'th') {
            yield new ComicTextPart(' ');
        }
    }

    private static function link(Element $node, ?int $heading): ComicTextPart
    {
        $text = self::inline($node);
        $id = $node->getAttribute('data-ref-id');
        $href = $node->getAttribute('href');
        if ($href !== null && trim($href) !== '') {
            if (! preg_match('~^(?:(?:https?:)?//(?:www\.)?comicvine\.(?:com|gamespot\.com))?/(?:[^/?#]+/)?((?:4000|4005|4050)-[1-9]\d*)/?(?:[?#].*)?$~iD', trim($href), $matches)
                || ($id !== null && $id !== $matches[1])) {
                return new ComicTextPart($text, heading: $heading);
            }
            $id = $matches[1];
        }
        if ($id === null || ! preg_match('/^(4000|4005|4050)-([1-9]\d*)$/D', $id, $parts)) {
            return new ComicTextPart($text, heading: $heading);
        }

        if ($parts[1] === '4005') {
            return new ComicTextPart($text, heading: $heading, characterRef: $parts[2]);
        }

        return $parts[1] === ComicVineProvider::VOLUME_PREFIX
            ? new ComicTextPart($text, comicRef: $parts[2], heading: $heading)
            : new ComicTextPart($text, issueId: $parts[2], heading: $heading);
    }
}
