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
