<?php

namespace App\Core\Http;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Convención de listados: ?search=&sort=campo|-campo&page=&per_page= (máx. 100).
 */
final class ListQuery
{
    public const MAX_PER_PAGE = 100;

    /**
     * @param  list<string>  $searchable  columnas para ?search (LIKE)
     * @param  list<string>  $sortable  columnas permitidas en ?sort
     */
    public static function paginate(
        Builder $query,
        Request $request,
        array $searchable = [],
        array $sortable = [],
        string $defaultSort = '-id',
    ): LengthAwarePaginator {
        $search = trim((string) $request->query('search', ''));

        if ($search !== '' && $searchable !== []) {
            $query->where(function (Builder $q) use ($searchable, $search): void {
                foreach ($searchable as $column) {
                    $q->orWhere($column, 'like', '%'.addcslashes($search, '%_\\').'%');
                }
            });
        }

        $sort = (string) $request->query('sort', $defaultSort);
        $column = ltrim($sort, '-');
        if (! in_array($column, $sortable, true)) {
            $sort = $defaultSort;
            $column = ltrim($sort, '-');
        }
        $query->orderBy(str_contains($column, '.') ? $column : $query->qualifyColumn($column), str_starts_with($sort, '-') ? 'desc' : 'asc');

        $perPage = min(max((int) $request->query('per_page', 15), 1), self::MAX_PER_PAGE);

        return $query->paginate($perPage)->withQueryString();
    }
}
