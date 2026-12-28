<?php

namespace App\Integrations\Discord;

use App\Notifications\Channels\Data\ChannelDigest;
use App\Notifications\Channels\Data\DigestLine;

/**
 * The daily digest as Discord message text (no embed boxes): a header, one
 * emoji-headed section per kind of title, a closing line — split into
 * several messages only when Discord's content limit forces it.
 */
final readonly class DiscordDigestComposer
{
    /** Discord caps message content at 2000 chars — pack with headroom. */
    private const CONTENT_LIMIT = 1900;

    /** Ceiling for one section's lines, so a section splits before packing. */
    private const SECTION_LIMIT = 1700;

    /**
     * @return non-empty-list<DiscordDigestPart>
     */
    public function messages(ChannelDigest $digest): array
    {
        $messages = [];
        $current = '📬 **'.$digest->heading.'**';
        $ids = [];

        foreach ($digest->sections as $section) {
            $label = '**'.$section->heading.'**';
            $heading = $section->emoji === null ? $label : "{$section->emoji} {$label}";

            foreach ($this->chunk($section->lines) as $index => $part) {
                // An oversized section continues without repeating its heading.
                $block = ($index === 0 ? $heading."\n" : '').$part->content;

                if (strlen($current) + strlen($block) + 2 > self::CONTENT_LIMIT) {
                    $messages[] = new DiscordDigestPart($current, $ids);
                    $current = '';
                    $ids = [];
                }

                $current .= ($current === '' ? '' : "\n\n").$block;
                array_push($ids, ...$part->notificationIds);
            }
        }

        $messages[] = new DiscordDigestPart($current."\n\n".$digest->closing, $ids);

        return $messages;
    }

    /**
     * One digest row: "• **subject**: label: meta", the subject linking to the
     * media page. `<>` around the URL keeps Discord from unfurling it into a
     * preview box.
     */
    private function line(DigestLine $line): string
    {
        $text = '• **['.$this->escapeMarkdown($line->subject).'](<'.$line->url.'>)**';

        if ($line->label !== '') {
            $text .= ': '.$line->label;
        }

        if ($line->meta !== null) {
            $text .= ': '.$this->escapeMarkdown($line->meta);
        }

        return $text;
    }

    /** Titles may carry Markdown-active characters; a stray `]` breaks the link. */
    private function escapeMarkdown(string $text): string
    {
        return addcslashes($text, '\\*_~`[]');
    }

    /**
     * @param  list<DigestLine>  $lines
     * @return list<DiscordDigestPart> line runs, each within one message's budget
     */
    private function chunk(array $lines): array
    {
        $chunks = [];
        $current = '';
        $ids = [];

        foreach ($lines as $entry) {
            $line = $this->line($entry);

            if ($current !== '' && strlen($current) + strlen($line) + 1 > self::SECTION_LIMIT) {
                $chunks[] = new DiscordDigestPart($current, $ids);
                $current = '';
                $ids = [];
            }

            $current .= ($current === '' ? '' : "\n").$line;
            if ($entry->notificationId !== null) {
                $ids[] = $entry->notificationId;
            }
        }

        if ($current !== '') {
            $chunks[] = new DiscordDigestPart($current, $ids);
        }

        return $chunks;
    }
}
