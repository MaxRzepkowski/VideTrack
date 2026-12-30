<?php

/**
 * The items of an RSS channel, in the order it lists them.
 *
 * @return list<SimpleXMLElement>
 */
function rssItems(string $xml): array
{
    $channel = simplexml_load_string($xml);

    expect($channel)->not->toBeFalse();

    return iterator_to_array($channel->channel->item, false);
}

/** @return array<string, list<string>> Unfolded event lines by UID, excluding timezone transitions. */
function icalEvents(string $ics): array
{
    preg_match_all('/BEGIN:VEVENT\r\n(.*?)\r\nEND:VEVENT/s', str_replace("\r\n ", '', $ics), $events);
    $byUid = [];
    foreach ($events[1] as $event) {
        preg_match('/^UID:([^\r\n]+)/m', $event, $match);
        expect($match)->toHaveCount(2);
        expect($byUid)->not->toHaveKey($match[1]);
        $byUid[$match[1]] = explode("\r\n", $event);
    }

    return $byUid;
}
