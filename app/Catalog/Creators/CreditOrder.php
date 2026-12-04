<?php

namespace App\Catalog\Creators;

/**
 * The order of a person's titles: the catalog's own (the film and book
 * catalogs list the most popular first), or by release, oldest first, for
 * going through a filmography in order.
 */
enum CreditOrder: string
{
    // The value is what API v1 and MCP clients send as `sort`; it keeps its spelling.
    case Catalog = 'catalogue';
    case Release = 'release';
}
