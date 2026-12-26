<?php

namespace App\Integrations\Yamtrack;

/** What Yamtrack tracks, by the name its export gives each type. */
enum YamtrackMediaType: string
{
    case Tv = 'tv';
    case Season = 'season';
    case Episode = 'episode';
    case Movie = 'movie';
    case Anime = 'anime';
    case Manga = 'manga';
    case Game = 'game';
    case Book = 'book';
    case Comic = 'comic';
    case BoardGame = 'boardgame';

    /** The code our types go by; one this instance does not have is reported as such. */
    public function type(): string
    {
        return $this === self::Tv ? 'show' : $this->value;
    }
}
