<?php

namespace App\Catalog\Providers\Mal;

use App\Catalog\TitleStatus;

/** Where a manga stands in its publication, as MAL's `status` names it. */
enum MangaPublicationStatus: string
{
    case Finished = 'finished';
    case Publishing = 'currently_publishing';
    case NotYetPublished = 'not_yet_published';
    case OnHiatus = 'on_hiatus';
    case Discontinued = 'discontinued';

    public function titleStatus(): TitleStatus
    {
        return match ($this) {
            self::Finished => TitleStatus::Finished,
            self::Publishing => TitleStatus::Publishing,
            self::NotYetPublished => TitleStatus::NotYetPublished,
            self::OnHiatus => TitleStatus::OnHiatus,
            self::Discontinued => TitleStatus::Discontinued,
        };
    }
}
