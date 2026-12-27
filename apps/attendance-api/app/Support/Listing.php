<?php

namespace App\Support;

use Illuminate\Support\Collection;

/** Search and pages for short lists put together from several tables. */
final class Listing
{
    public const PER_PAGE = 20;

    /** Rows where every word of the search is in one of the fields. @param list<string> $fields */
    public static function search(Collection $rows, ?string $search, array $fields): Collection
    {
        $words = preg_split('/\s+/', mb_strtolower(trim($search ?? '')), -1, PREG_SPLIT_NO_EMPTY);

        return $words ? $rows->filter(function ($row) use ($words, $fields) {
            $text = mb_strtolower(implode(' ', array_map(fn ($f) => (string) $row[$f], $fields)));

            return collect($words)->every(fn ($word) => str_contains($text, $word));
        }) : $rows;
    }

    /** @return array{rows: Collection, total: int, page: int, pages: int} the last page when there are fewer */
    public static function page(Collection $rows, int $page, int $size = self::PER_PAGE): array
    {
        $pages = max(1, (int) ceil($rows->count() / $size));
        $page = min(max(1, $page), $pages);

        return ['rows' => $rows->forPage($page, $size)->values(), 'total' => $rows->count(), 'page' => $page, 'pages' => $pages];
    }
}
