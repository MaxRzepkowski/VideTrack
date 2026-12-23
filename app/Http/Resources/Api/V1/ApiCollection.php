<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * A list of API v1 resources. A paged one describes its page in camelCase
 * like every other answer — the framework's default is snake_case.
 *
 * @phpstan-type PageMeta array{currentPage: int, lastPage: int, perPage: int, total: int, from: int|null, to: int|null}
 * @phpstan-type PageLinks array{first: string, last: string, prev: string|null, next: string|null}
 */
class ApiCollection extends AnonymousResourceCollection
{
    /**
     * @param  array{current_page: int, last_page: int, per_page: int, total: int, from: int|null, to: int|null, first_page_url: string, last_page_url: string, prev_page_url: string|null, next_page_url: string|null}  $paginated
     * @param  array<string, mixed>  $default
     * @return array{meta: PageMeta, links: PageLinks}
     */
    public function paginationInformation(Request $request, array $paginated, array $default): array
    {
        return self::described($paginated);
    }

    /**
     * A page as v1 describes it, for an answer that carries a page of
     * something inside a resource of its own (a list and its positions).
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param  LengthAwarePaginator<TKey, TValue>  $page
     * @return array{meta: PageMeta, links: PageLinks}
     */
    public static function describePage(LengthAwarePaginator $page): array
    {
        return self::described([
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
            'first_page_url' => $page->url(1),
            'last_page_url' => $page->url($page->lastPage()),
            'prev_page_url' => $page->previousPageUrl(),
            'next_page_url' => $page->nextPageUrl(),
        ]);
    }

    /**
     * @param  array{current_page: int, last_page: int, per_page: int, total: int, from: int|null, to: int|null, first_page_url: string, last_page_url: string, prev_page_url: string|null, next_page_url: string|null}  $paginated
     * @return array{meta: PageMeta, links: PageLinks}
     */
    private static function described(array $paginated): array
    {
        return [
            'meta' => [
                'currentPage' => $paginated['current_page'],
                'lastPage' => $paginated['last_page'],
                'perPage' => $paginated['per_page'],
                'total' => $paginated['total'],
                'from' => $paginated['from'],
                'to' => $paginated['to'],
            ],
            'links' => [
                'first' => $paginated['first_page_url'],
                'last' => $paginated['last_page_url'],
                'prev' => $paginated['prev_page_url'],
                'next' => $paginated['next_page_url'],
            ],
        ];
    }
}
