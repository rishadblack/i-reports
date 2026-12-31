<?php

namespace Rishadblack\IReports\Traits;

use Closure;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\LazyCollection;
use ReflectionMethod;
use Rishadblack\IReports\BaseReportController;
use Rishadblack\IReports\Support\Like;
use Rishadblack\IReports\Views\Column;

trait WithQueryBuilder
{
    protected ?Builder $builder = null;

    /** @var array<int, string|Expression> */
    protected array $additionalSelects = [];

    /** Joins this trait added for relation columns; any other join comes from the report itself. */
    protected int $relationJoins = 0;

    /** While true, columns with an aggregate are selected and joined even when the user hid them. */
    protected bool $aggregating = false;

    /** While true, rows are read for the package's own column-based output, not for a custom view. */
    protected bool $columnsOnly = false;

    /** @var array<string, int> Row counts already read by this instance, keyed by query. */
    protected array $totals = [];

    public function setBuilder(Builder $builder): void
    {
        $this->builder = $builder;
    }

    /**
     * @param  string|Expression|array<int, string|Expression>  $selects
     */
    public function setAdditionalSelects(string|Expression|array $selects): static
    {
        $this->additionalSelects = is_array($selects) ? array_values($selects) : [$selects];

        return $this;
    }

    /**
     * @return array<int, string|Expression>
     */
    public function getAdditionalSelects(): array
    {
        return $this->additionalSelects;
    }

    public function getBuilder(): Builder
    {
        if ($this->builder === null) {
            $this->setBuilder($this->builder());
        }

        return $this->builder;
    }

    /**
     * A new, unmodified query from builder().
     */
    public function freshBuilder(): Builder
    {
        return $this->builder();
    }

    /**
     * The filtered, searched and sorted query with relation joins but without selects.
     */
    public function baseBuilder(?Builder $builder = null): Builder
    {
        $this->setBuilder($builder ?? $this->builder());
        $this->relationJoins = 0;
        $this->joinRelations();
        $this->applyFilters();
        $this->applySearch();
        $this->applySort();

        return $this->getBuilder();
    }

    /**
     * The one query behind every output: rows, counts and totals are all read from it. Base query
     * plus selects and additionalQuery(), always in a complete order, so no row is repeated or
     * skipped between pages and chunks.
     */
    public function exportBuilder(): Builder
    {
        $this->baseBuilder();
        $this->selectFields();
        $this->setBuilder($this->additionalQuery($this->getBuilder()));
        $this->selectPrimaryKey();
        $this->eagerLoadRelationColumns();

        return $this->setBuilderAndGet($this->withStableOrder($this->getBuilder()));
    }

    /**
     * Eager load the relations behind relation columns ("country.name" loads country), so views
     * and format() callbacks can use $row->country without lazy loading, as in 0.1.x. The
     * column values themselves come from the joins. Off with config i-reports.eager_load_relations.
     */
    protected function eagerLoadRelationColumns(): void
    {
        $builder = $this->getBuilder();

        if (! config('i-reports.eager_load_relations', true) || ! $this->rowsNeedRelations() || ! empty($builder->getQuery()->groups) || $builder->getQuery()->distinct) {
            return;
        }

        $model = $builder->getModel();

        foreach ($this->getSelectedColumnsForQuery() as $column) {
            if (! $column->hasRelations()) {
                continue;
            }

            $builder->with($column->getRelationString());
            $first = $model->{$column->getRelations()->first()}();

            // A belongs-to relation needs its foreign key to load.
            if ($first instanceof BelongsTo && ! $this->selectsColumn($builder, $first->getQualifiedForeignKeyName())) {
                $builder->addSelect($first->getQualifiedForeignKeyName());
            }
        }
    }

    /**
     * Column values come from the joins. The relation models are only read by a custom view, by
     * map() or by a column callback that receives the row.
     */
    protected function rowsNeedRelations(): bool
    {
        if (! $this->columnsOnly || (new ReflectionMethod($this, 'map'))->getDeclaringClass()->getName() !== BaseReportController::class) {
            return true;
        }

        return $this->getColumns()->contains(fn (Column $column) => $column->usesRow());
    }

    /**
     * Run $callback while rows are read for column-based output only.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    protected function forColumnsOnly(Closure $callback): mixed
    {
        $previous = $this->columnsOnly;
        $this->columnsOnly = true;

        try {
            return $callback();
        } finally {
            $this->columnsOnly = $previous;
        }
    }

    protected function selectsColumn(Builder $builder, string $qualified): bool
    {
        [$table, $name] = array_pad(explode('.', $qualified, 2), 2, '');

        foreach ((array) $builder->getQuery()->columns as $column) {
            if ($column === '*' || $column === "{$table}.*" || $column === $qualified || $column === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * The export rows, read from the database in chunks.
     *
     * The sorted keys are read once and every chunk is fetched by key, so the database sorts one
     * time instead of once per chunk, and rows added or removed meanwhile cannot shift the chunks.
     * Queries without a usable key (grouped, distinct, own joins) are read page by page.
     *
     * @return LazyCollection<int, Model>
     */
    public function exportRows(int $chunkSize): LazyCollection
    {
        $builder = $this->forColumnsOnly(fn () => $this->exportBuilder());
        $context = $this->context();

        if (! $this->canReadByKey($builder)) {
            return LazyCollection::make(function () use ($builder, $chunkSize, $context) {
                foreach ($builder->lazy($chunkSize) as $index => $row) {
                    if ($index % $chunkSize === 0) {
                        $context->reportProgress();
                    }

                    yield $row;
                }
            });
        }

        return LazyCollection::make(function () use ($builder, $chunkSize, $context) {
            $key = $builder->getModel()->getQualifiedKeyName();

            foreach (array_chunk($this->sortedKeys($builder), $chunkSize) as $keys) {
                $context->reportProgress();
                $chunk = (clone $builder)->reorder();
                $this->nestWheres($chunk->getQuery());

                $rows = [];

                foreach ($chunk->addSelect($key.' as i_reports_key')->whereIn($key, $keys)->get() as $row) {
                    $rows[$row->getAttributes()['i_reports_key']] = $row;
                    unset($row->i_reports_key);
                }

                foreach ($keys as $id) {
                    if (isset($rows[$id])) {
                        yield $rows[$id];
                    }
                }
            }
        });
    }

    /**
     * @return array<int, int|string>
     */
    protected function sortedKeys(Builder $builder): array
    {
        $query = (clone $builder)->toBase();
        $key = $builder->getModel()->getQualifiedKeyName();

        // The selects are only needed when the order may refer to one of their aliases.
        $ordersByTableColumns = collect($query->orders ?? [])->every(fn (array $order) => is_string($order['column'] ?? null) && str_contains($order['column'], '.'));

        if ($ordersByTableColumns) {
            $query->columns = null;
            $query->bindings['select'] = [];
        }

        $keys = [];

        foreach ($query->addSelect($key.' as i_reports_key')->cursor() as $row) {
            $keys[] = $row->i_reports_key;
        }

        return $keys;
    }

    protected function canReadByKey(Builder $builder): bool
    {
        $query = $builder->getQuery();

        return empty($query->groups)
            && empty($query->havings)
            && empty($query->unions)
            && ! $query->distinct
            && $query->limit === null
            && $query->offset === null
            && $query->from === $builder->getModel()->getTable()
            && count($query->joins ?? []) === $this->relationJoins
            && filled($builder->getModel()->getKeyName())
            && ! $this->selectsAggregate($query);
    }

    /**
     * Put the existing conditions in one group, so a condition added afterwards applies to all
     * of them even when the report uses orWhere().
     */
    protected function nestWheres(QueryBuilder $query): void
    {
        if (count($query->wheres) < 2) {
            return;
        }

        $nested = $query->forNestedWhere();
        $nested->wheres = $query->wheres;
        $query->wheres = [['type' => 'Nested', 'query' => $nested, 'boolean' => 'and']];
    }

    /**
     * Whether the select list aggregates without GROUP BY (selectRaw('SUM(...)')): one row, no key.
     */
    protected function selectsAggregate(QueryBuilder $query): bool
    {
        foreach ((array) $query->columns as $column) {
            $sql = $column instanceof Expression ? trim((string) $column->getValue($query->getGrammar())) : '';

            if (preg_match('/^(sum|count|avg|min|max|group_concat|string_agg|array_agg|json_agg|json_arrayagg)\s*\(/i', $sql) && ! preg_match('/\bover\s*\(/i', $sql)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Complete the order of a query with its primary key, so rows with equal sort values keep
     * their place between pages and chunks. Grouped and distinct queries cannot be ordered by the
     * key (MySQL strict mode, PostgreSQL); they are ordered by their own columns.
     */
    public function withStableOrder(Builder $builder): Builder
    {
        $query = $builder->getQuery();

        if (! empty($query->unions) || $this->selectsAggregate($query)) {
            return $builder;
        }

        if (! empty($query->groups)) {
            foreach ($query->groups as $group) {
                if (! $this->isOrderedBy($query, $group)) {
                    $builder->orderBy($group);
                }
            }

            return $builder;
        }

        if ($query->distinct) {
            foreach (empty($query->orders) ? (array) $query->columns : [] as $column) {
                if (is_string($column) && ! str_contains($column, '*')) {
                    return $builder->orderBy(preg_replace('/\s+as\s+.*$/i', '', $column) ?? $column);
                }
            }

            return $builder;
        }

        $model = $builder->getModel();

        if (blank($model->getKeyName()) || $query->from !== $model->getTable() || $this->isOrderedBy($query, $model->getKeyName()) || $this->isOrderedBy($query, $model->getQualifiedKeyName())) {
            return $builder;
        }

        // The direction of the last column, so an index on it can serve the whole order.
        $orders = $query->orders ?? [];
        $last = end($orders);

        return $builder->orderBy($model->getQualifiedKeyName(), is_array($last) ? ($last['direction'] ?? 'asc') : 'asc');
    }

    protected function isOrderedBy(QueryBuilder $query, mixed $column): bool
    {
        return collect($query->orders ?? [])->contains(fn (array $order) => ($order['column'] ?? null) === $column);
    }

    /**
     * Always load the model key so format(), map() and links can use $row->id, unless the
     * query is grouped (adding a column would break GROUP BY) or already selects it.
     */
    protected function selectPrimaryKey(): void
    {
        $builder = $this->getBuilder();
        $query = $builder->getQuery();
        $keyName = $builder->getModel()->getKeyName();

        if (! empty($query->groups) || $query->distinct || ! empty($query->unions) || ! is_string($keyName) || $keyName === '') {
            return;
        }

        foreach ((array) $query->columns as $column) {
            // A raw select (selectRaw, DB::raw) may aggregate; adding the key would break it.
            if (! is_string($column)) {
                return;
            }

            if ($column === '*' || str_ends_with($column, '.*') || $column === $keyName || str_ends_with($column, ' as '.$keyName) || $column === $builder->getModel()->qualifyColumn($keyName)) {
                return;
            }
        }

        $builder->addSelect($builder->getModel()->qualifyColumn($keyName));
    }

    /**
     * Count of rows matching the current filters and search. Read once per query and instance.
     */
    public function total(): int
    {
        $query = $this->countQuery();

        return $this->totals[$this->queryKey($query)] ??= $query->count();
    }

    /**
     * The row count for the viewer: config i-reports.count.mode "cached" keeps it for
     * count.ttl seconds, so paging through a report does not count again on every click.
     */
    public function viewerTotal(bool $fresh = false): int
    {
        $ttl = (int) config('i-reports.count.ttl', 30);

        if ($this->getCountMode() !== 'cached' || $ttl <= 0) {
            return $this->total();
        }

        $key = 'i-reports:count:'.$this->queryKey($this->countQuery());
        $cached = $fresh ? null : Cache::get($key);

        if (is_numeric($cached)) {
            return (int) $cached;
        }

        $total = $this->total();
        Cache::put($key, $total, $ttl);

        return $total;
    }

    /**
     * Number of rows from $offset, at most $limit. For reports that never count all rows.
     */
    public function countUpTo(int $offset, int $limit): int
    {
        $query = $this->exportBuilder()->toBase();

        if (! $this->needsRowsForTotals($query)) {
            $query->columns = [new Expression('1 as i_reports_row')];
            $query->bindings['select'] = [];
            $query->reorder();
        }

        return $this->wrapRows($this->sliceRows($query, $offset, $limit))->count();
    }

    /**
     * Read $size rows from $offset, inside the limit and offset the report's own query may have.
     *
     * @template TQuery of Builder|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    protected function sliceRows(Builder|QueryBuilder $query, int $offset, int $size): Builder|QueryBuilder
    {
        $base = $query instanceof Builder ? $query->getQuery() : $query;
        $limit = $base->getLimit();
        $start = (int) $base->getOffset() + $offset;

        $base->offset($start)->limit($limit === null ? $size : max(0, min($size, $limit - $offset)));

        return $query;
    }

    protected function countQuery(): QueryBuilder
    {
        $query = $this->exportBuilder()->reorder()->toBase();

        if ($this->needsRowsForTotals($query)) {
            return $this->wrapRows($query);
        }

        $query->columns = null;
        $query->bindings['select'] = [];

        return $query;
    }

    /**
     * Whether totals must be read from the finished rows: grouping, HAVING, DISTINCT, unions and
     * limits change which rows there are.
     */
    protected function needsRowsForTotals(QueryBuilder $query): bool
    {
        return ! empty($query->groups) || ! empty($query->havings) || ! empty($query->unions) || $query->distinct
            || $query->limit !== null || $query->offset !== null || $this->selectsAggregate($query);
    }

    protected function wrapRows(QueryBuilder $query): QueryBuilder
    {
        $columns = $query->columns;

        // "*" also covers the joined relations, whose columns repeat the names of the report's table.
        if ($columns !== null && is_string($query->from) && (! $query->distinct || count($query->joins ?? []) === $this->relationJoins)) {
            $table = preg_split('/\s+as\s+/i', $query->from) ?: [$query->from];
            $columns = array_map(fn (mixed $column): mixed => $column === '*' ? end($table).'.*' : $column, $columns);
        }

        $query->columns = $columns === null ? null : $this->withoutRepeatedColumns($columns);

        return $query->newQuery()->fromSub($query, 'i_reports_rows');
    }

    /**
     * MySQL refuses a derived table with the same column twice ("customers.*" next to
     * "customers.name as name"), so plain columns another select already provides are left out.
     *
     * @param  array<int, mixed>  $columns
     * @return array<int, mixed>
     */
    protected function withoutRepeatedColumns(array $columns): array
    {
        $wildcards = [];
        $names = [];
        $kept = [];

        foreach ($columns as $column) {
            if (is_string($column) && str_ends_with($column, '.*')) {
                $wildcards[] = substr($column, 0, -2);
            }
        }

        foreach ($columns as $column) {
            if (is_string($column) && ! str_ends_with($column, '*')) {
                [$source, $alias] = array_pad(preg_split('/\s+as\s+/i', $column, 2) ?: [$column], 2, null);
                $field = (string) str($source)->afterLast('.');
                $alias ??= $field;
                $table = str_contains($source, '.') ? (string) str($source)->beforeLast('.') : null;

                if (isset($names[$alias]) || ($alias === $field && in_array($table, $wildcards, true))) {
                    continue;
                }

                $names[$alias] = true;
            }

            $kept[] = $column;
        }

        return $kept;
    }

    /**
     * Identifies a query and everything that decides its result: SQL, values, database and user.
     */
    protected function queryKey(QueryBuilder $query): string
    {
        $connection = $query->getConnection();
        $database = $connection instanceof Connection
            ? [$connection->getName(), $connection->getConfig('host'), $connection->getConfig('port'), $connection->getDatabaseName()]
            : [];

        return hash('sha256', serialize([$query->toSql(), $connection->prepareBindings($query->getBindings()), $database, Auth::getDefaultDriver(), Auth::id()]));
    }

    /**
     * Paginate. When the viewer already counted the rows, the total travels in the token and
     * no second COUNT query runs.
     */
    public function paginate(Builder $query): LengthAwarePaginator
    {
        $perPage = min($this->context()->getPerPage($this->getPagination()), (int) config('i-reports.max_per_page', 1000));
        $page = $this->context()->getPage();
        $total = $this->context()->getTotal();

        $total ??= $this->total();
        $items = $total > 0 ? $this->sliceRows($query, ($page - 1) * $perPage, $perPage)->get() : $query->getModel()->newCollection();

        return new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]);
    }

    /**
     * Aggregates (sum, avg, ...) for the columns that asked for one, over the whole filtered set.
     *
     * A total with its own SQL (sum($format, $sql)) is read from that. A custom() column is read from the select that has its name (addSelect(['paid' => $subQuery])). Otherwise its value
     * is worked out in map(), so the rows are read once more for it, up to config('i-reports.mapped_totals_max_rows').
     *
     * @return array<string, mixed>
     */
    public function aggregates(): array
    {
        $columns = $this->getColumns()->filter(fn (Column $column) => $column->hasAggregate());

        if ($columns->isEmpty()) {
            return [];
        }

        $this->aggregating = true;

        try {
            $query = $this->exportBuilder()->reorder()->toBase();
        } finally {
            $this->aggregating = false;
        }

        $fromRows = $this->needsRowsForTotals($query);
        $selected = $columns->filter(fn (Column $column) => $column->isCustom() && $column->getAggregateSql() === null && $this->selectsAlias($query, $column->getColumnSelectName()));
        $plain = $columns->filter(fn (Column $column) => ! $column->isCustom() || $column->getAggregateSql() !== null);
        $mapped = $columns->filter(fn (Column $column) => $column->isCustom() && $column->getAggregateSql() === null && ! $selected->contains($column));

        if ($fromRows) {
            $results = $this->readAggregates($this->wrapRows($query), $plain->merge($selected), true);
        } else {
            $results = [];

            if ($selected->isNotEmpty()) {
                // Only the selects that have a name of their own are needed, and only those can hold bindings.
                $rows = clone $query;
                $rows->columns = array_values(array_filter((array) $rows->columns, fn (mixed $select): bool => $select instanceof Expression || (is_string($select) && preg_match('/\sas\s/i', $select) === 1)));
                $results = $this->readAggregates($query->newQuery()->fromSub($rows, 'i_reports_rows'), $selected, true);
            }

            if ($plain->isNotEmpty()) {
                // The report's own select list is replaced by the aggregates, so its bindings go too: a sub-select with a
                // bound value (addSelect([... => $subQuery])) would otherwise shift every where binding by one.
                $query->columns = null;
                $query->bindings['select'] = [];
                $results += $this->readAggregates($query, $plain, false);
            }
        }

        $results += $mapped->isEmpty() ? [] : $this->mappedAggregates($mapped);

        // In the order of the columns, however each total was read.
        return $columns->map(fn (Column $column) => $column->getName())
            ->filter(fn (string $name) => array_key_exists($name, $results))
            ->mapWithKeys(fn (string $name) => [$name => $results[$name]])
            ->all();
    }

    /**
     * @param  Collection<int, Column>  $columns
     * @return array<string, mixed>
     */
    protected function readAggregates(QueryBuilder $query, Collection $columns, bool $fromRows): array
    {
        if ($columns->isEmpty()) {
            return [];
        }

        $grammar = $query->getGrammar();
        $columns = $columns->values();

        foreach ($columns as $index => $column) {
            $function = strtoupper((string) $column->getAggregate());
            // "country.name" is one column name of the derived rows, not a table and a column.
            $source = $column->getAggregateSql() ?? ($fromRows
                ? substr($grammar->wrap('x as '.$column->getColumnSelectName()), strlen($grammar->wrap('x').' as '))
                : $grammar->wrap($column->getColumn()));
            $query->addSelect(new Expression("{$function}({$source}) as ".$grammar->wrap("aggregate_{$index}")));
        }

        $row = $query->first();
        $results = [];

        foreach ($columns as $index => $column) {
            $results[$column->getName()] = $row->{"aggregate_{$index}"} ?? null;
        }

        return $results;
    }

    /**
     * Whether a select of the query has this name ("... as name").
     */
    protected function selectsAlias(QueryBuilder $query, string $name): bool
    {
        foreach ((array) $query->columns as $select) {
            $sql = $select instanceof ExpressionContract ? (string) $select->getValue($query->getGrammar()) : (is_string($select) ? $select : '');

            if (preg_match('/\sas\s+[`"\[]?'.preg_quote($name, '/').'[`"\]]?\s*$/i', $sql) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Totals of values that only exist after map(). A total is left out, not guessed, when the report has more rows than
     * the limit or no row has a number.
     *
     * @param  Collection<int, Column>  $columns
     * @return array<string, mixed>
     */
    protected function mappedAggregates(Collection $columns): array
    {
        $limit = (int) config('i-reports.mapped_totals_max_rows', 5000);

        if ((new ReflectionMethod($this, 'map'))->getDeclaringClass()->getName() === BaseReportController::class || $this->total() > $limit) {
            return [];
        }

        $values = [];

        foreach ($this->exportRows(1000)->chunk(1000) as $chunk) {
            foreach ($this->map(new EloquentCollection($chunk->all())) as $row) {
                foreach ($columns as $column) {
                    $value = $column->getValue($row);

                    if ($value !== null && $value !== '' && (is_numeric($value) || $column->getAggregate() === 'count')) {
                        $values[$column->getName()][] = $value;
                    }
                }
            }
        }

        $results = [];

        foreach ($columns as $column) {
            $found = $values[$column->getName()] ?? [];

            if ($found === []) {
                continue;
            }

            $results[$column->getName()] = match ($column->getAggregate()) {
                'sum' => array_sum($found),
                'avg' => array_sum($found) / count($found),
                'count' => count($found),
                'min' => min($found),
                'max' => max($found),
                default => null,
            };
        }

        return $results;
    }

    protected function applyFilters(): Builder
    {
        $values = $this->context()->getFilters();

        foreach ($this->getFilters() as $filter) {
            $key = $filter->key();

            if (array_key_exists($key, $values)) {
                $filter->apply($this->getBuilder(), $values[$key]);
            }
        }

        return $this->getBuilder();
    }

    protected function applySearch(): Builder
    {
        $search = $this->context()->getSearch();

        if ($search === '') {
            return $this->getBuilder();
        }

        $searchableColumns = $this->getColumns()
            ->filter(fn (Column $column) => $column->isSearchable() && ! $column->isCustom())
            ->map(fn (Column $column) => $column->getColumn())
            ->all();

        // A custom (not selected) searchable column is searched by its name, as in 0.1.x:
        // "field" on the base table, or "relation.field" through whereHas.
        $customFields = $this->getColumns()
            ->filter(fn (Column $column) => $column->isSearchable() && $column->isCustom())
            ->map(fn (Column $column) => $column->getName())
            ->all();

        $extraFields = array_values(array_unique([...$customFields, ...$this->getSearchField()]));

        if (count($searchableColumns) > 0 || count($extraFields) > 0) {
            $this->getBuilder()->where(function (Builder $query) use ($searchableColumns, $extraFields, $search) {
                foreach ($searchableColumns as $qualifiedColumn) {
                    Like::contains($query, $qualifiedColumn, $search, 'or');
                }

                foreach ($extraFields as $field) {
                    $this->applySearchField($query, $field, $search);
                }
            });
        }

        return $this->setBuilderAndGet($this->search($this->getBuilder(), $search));
    }

    /**
     * Search an extra field: "field", "relation.nested.field", "col->json.path" or
     * "relation.col->json.path". JSON values are compared case-insensitively.
     */
    protected function applySearchField(Builder $query, string $field, string $search): void
    {
        [$path, $jsonPath] = array_pad(explode('->', $field, 2), 2, null);
        $segments = explode('.', $path);
        $column = array_pop($segments);
        $relationPath = implode('.', $segments);

        $constrain = function (Builder $target, string $boolean) use ($column, $jsonPath, $search): void {
            $qualified = $target->getModel()->getTable().'.'.$column;

            if ($jsonPath === null || $jsonPath === '') {
                Like::contains($target, $qualified, $search, $boolean);

                return;
            }

            $wrapped = $target->getQuery()->getGrammar()->wrap($qualified.'->'.str_replace('.', '->', $jsonPath));
            $escape = in_array(Like::driver($target), ['mysql', 'mariadb', 'pgsql'], true) ? '' : " ESCAPE '\\'";
            $target->whereRaw("LOWER({$wrapped}) LIKE ?{$escape}", ['%'.mb_strtolower(Like::escape($search)).'%'], $boolean);
        };

        if ($relationPath === '') {
            $constrain($query, 'or');

            return;
        }

        $query->orWhereHas($relationPath, fn (Builder $relationQuery) => $constrain($relationQuery, 'and'));
    }

    protected function applySort(): Builder
    {
        $requested = $this->context()->getSortField();
        $direction = $this->context()->getSortDirection();
        $sortColumn = null;

        if ($requested !== null) {
            $column = $this->getColumnByName($requested);

            if ($column !== null && $column->isSortable() && ! $column->isCustom()) {
                $sortColumn = $column->getColumn();
            }
        }

        if ($sortColumn === null) {
            [$sortColumn, $defaultDirection] = $this->getDefaultSortField();
            $direction = strtolower($defaultDirection ?? 'asc');
            $direction = in_array($direction, ['asc', 'desc'], true) ? $direction : 'asc';
        }

        if ($sortColumn) {
            $this->getBuilder()->orderBy($sortColumn, $direction);
        }

        $this->applyGroupOrder();

        return $this->getBuilder();
    }

    /**
     * Sort by the group column first. Otherwise a group is cut into pieces by the user's sort, and
     * each piece gets its own header and subtotal.
     */
    protected function applyGroupOrder(): void
    {
        $column = $this->getGroupBy() !== null ? $this->getColumnByName($this->getGroupBy()) : null;

        if ($column === null || $column->isCustom()) {
            return;
        }

        $query = $this->getBuilder()->getQuery();
        $first = ['column' => $column->getColumn(), 'direction' => 'asc'];
        $others = [];

        foreach ($query->orders ?? [] as $order) {
            if (in_array($order['column'] ?? null, [$column->getColumn(), $column->getField()], true)) {
                $first = $order;
            } else {
                $others[] = $order;
            }
        }

        $query->orders = [$first, ...$others];
    }

    /**
     * The column the current request sorts by, when it is allowed.
     *
     * @return array{0: string, 1: string}|null
     */
    public function getActiveSort(): ?array
    {
        $requested = $this->context()->getSortField();

        if ($requested === null) {
            return null;
        }

        $column = $this->getColumnByName($requested);

        if ($column === null || ! $column->isSortable()) {
            return null;
        }

        return [$column->getName(), $this->context()->getSortDirection()];
    }

    protected function selectFields(): Builder
    {
        $builder = $this->getBuilder();

        foreach ($this->getAdditionalSelects() as $select) {
            $builder->addSelect($select);
        }

        foreach ($this->getSelectedColumnsForQuery() as $column) {
            $builder->addSelect($column->getColumn().' as '.$column->getColumnSelectName());
        }

        return $builder;
    }

    protected function joinRelations(): Builder
    {
        foreach ($this->getSelectedColumnsForQuery() as $column) {
            if ($column->hasRelations()) {
                $this->joinRelation($column);
            }
        }

        return $this->getBuilder();
    }

    /**
     * Join the relations of a column. Every join matches at most one row, the one Eloquent would
     * load: it follows the relation's own conditions, soft deletes and global scopes. So a column
     * can neither remove rows from the report nor repeat them.
     */
    protected function joinRelation(Column $column): Builder
    {
        $alias = null;
        $parentAlias = null;
        $model = $this->getBuilder()->getModel();

        foreach ($column->getRelations() as $name) {
            $relation = Relation::noConstraints(fn () => $model->{$name}());
            $alias = $this->getTableAlias($alias, $name);

            if ($relation instanceof HasOne || $relation instanceof MorphOne) {
                $parent = $parentAlias === null ? $relation->getQualifiedParentKeyName() : "{$parentAlias}.{$relation->getLocalKeyName()}";
                $this->joinOne($relation, $alias, $parent);
            } elseif ($relation instanceof BelongsTo) {
                $parent = $parentAlias === null ? $relation->getQualifiedForeignKeyName() : "{$parentAlias}.{$relation->getForeignKeyName()}";
                $this->joinOwner($relation, $alias, $parent);
            }

            $parentAlias = $alias;
            $model = $relation->getRelated();
        }

        return $this->getBuilder();
    }

    protected function joinOwner(BelongsTo $relation, string $alias, string $parent): void
    {
        $table = $relation->getRelated()->getTable();
        $ownerKey = $relation->getOwnerKeyName();
        $conditions = $relation->getQuery()->toBase();

        if (empty($conditions->wheres) && empty($conditions->joins) && empty($conditions->beforeQueryCallbacks)) {
            $this->performJoin("{$table} AS {$alias}", $parent, "{$alias}.{$ownerKey}");

            return;
        }

        $this->joinSingleRow($relation, $alias, $ownerKey, $parent, $ownerKey);
    }

    protected function joinOne(HasOne|MorphOne $relation, string $alias, string $parent): void
    {
        $related = $relation->getRelated();
        $foreignKey = $relation->getForeignKeyName();

        // latestOfMany() and friends already return one row per parent.
        if ($relation->isOneOfMany()) {
            if (! $this->hasJoined($alias)) {
                $rows = $relation->getQuery()->toBase();
                $rows->columns ??= [$related->getTable().'.*'];

                $this->getBuilder()->leftJoinSub($rows, $alias, function (JoinClause $join) use ($relation, $alias, $foreignKey, $parent) {
                    $join->on("{$alias}.{$foreignKey}", '=', $parent);

                    if ($relation instanceof MorphOne) {
                        $join->where("{$alias}.{$relation->getMorphType()}", $relation->getMorphClass());
                    }
                });
                $this->relationJoins++;
            }

            return;
        }

        if (blank($related->getKeyName())) {
            $this->performJoin("{$related->getTable()} AS {$alias}", "{$alias}.{$foreignKey}", $parent);

            return;
        }

        $this->joinSingleRow($relation, $alias, $foreignKey, $parent, $related->getKeyName());
    }

    /**
     * LEFT JOIN the related table on the key of the one row the relation returns for each parent.
     *
     * @param  BelongsTo<Model, Model>|HasOne<Model, Model>|MorphOne<Model, Model>  $relation
     */
    protected function joinSingleRow(BelongsTo|HasOne|MorphOne $relation, string $alias, string $matchColumn, string $parent, string $keyName): void
    {
        if ($this->hasJoined($alias)) {
            return;
        }

        $table = $relation->getRelated()->getTable();
        $row = clone $relation->getQuery();
        $inner = $table;

        // Inside the sub-query the related table must not hide the parent of the same name.
        if ((string) str($parent)->beforeLast('.') === $table) {
            $inner = 'i_reports_'.$alias;
            $row->setModel((clone $row->getModel())->setTable($inner));
            $row->from("{$table} as {$inner}");
        }

        $row->whereColumn("{$inner}.{$matchColumn}", '=', $parent);

        if ($relation instanceof MorphOne) {
            $row->where("{$inner}.{$relation->getMorphType()}", $relation->getMorphClass());
        }

        if (empty($row->getQuery()->orders)) {
            $row->orderBy("{$inner}.{$keyName}");
        }

        $row = $row->select("{$inner}.{$keyName}")->limit(1)->toBase();

        $this->getBuilder()->leftJoin("{$table} AS {$alias}", fn (JoinClause $join) => $join->where("{$alias}.{$keyName}", '=', $row));
        $this->relationJoins++;
    }

    protected function hasJoined(string $alias): bool
    {
        $query = $this->getBuilder()->getQuery();
        $suffix = ' as '.$query->getGrammar()->wrap($alias);

        foreach ($query->joins ?? [] as $join) {
            $table = $join->table instanceof Expression ? (string) $join->table->getValue($query->getGrammar()) : (string) $join->table;

            if (str_ends_with(strtolower($table), strtolower(" as {$alias}")) || str_ends_with(strtolower($table), strtolower($suffix))) {
                return true;
            }
        }

        return false;
    }

    protected function performJoin(string $table, string $foreign, string $other, string $type = 'left'): Builder
    {
        $joined = array_map(fn ($join) => $join->table, $this->getBuilder()->getQuery()->joins ?? []);

        if (! in_array($table, $joined, true)) {
            $this->getBuilder()->join($table, $foreign, '=', $other, $type);
            $this->relationJoins++;
        }

        return $this->getBuilder();
    }

    /**
     * Resolve the join alias for a relation column without touching the query.
     */
    protected function getTableForColumn(Column $column): ?string
    {
        $alias = null;
        $model = $this->getBuilder()->getModel();

        foreach ($column->getRelations() as $relationPart) {
            $relation = $model->{$relationPart}();

            if ($relation instanceof HasOne || $relation instanceof BelongsTo || $relation instanceof MorphOne) {
                $alias = $this->getTableAlias($alias, $relationPart);
            }

            $model = $relation->getRelated();
        }

        return $alias;
    }

    protected function getTableAlias(?string $currentTableAlias, string $relationPart): string
    {
        return $currentTableAlias ? $currentTableAlias.'_'.$relationPart : $relationPart;
    }

    protected function setBuilderAndGet(Builder $builder): Builder
    {
        $this->setBuilder($builder);

        return $builder;
    }
}
