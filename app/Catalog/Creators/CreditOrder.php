<?php

namespace App\Catalog\Creators;

/**
 * The order of a person's titles: the catalogue's own (the film and book
 * catalogues list the most popular first), or by release, oldest first, for
 * going through a filmography in order.
 */
enum CreditOrder: string
{
    case Catalogue = 'catalogue';
    case Release = 'release';
}
