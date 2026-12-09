<?php

namespace App\Support;

use Illuminate\Pagination\LengthAwarePaginator;

/** What the admin <Pagination> component needs to know about a page (B50). */
class Paging
{
    public const PER_PAGE = 50;

    public static function meta(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
            'prev_url' => $page->previousPageUrl(),
            'next_url' => $page->nextPageUrl(),
        ];
    }
}
