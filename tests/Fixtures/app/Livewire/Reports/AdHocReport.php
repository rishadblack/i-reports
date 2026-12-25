<?php

namespace App\Livewire\Reports;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Rishadblack\IReports\BaseReportController;

/**
 * A report defined by the test that uses it, see adHoc() in tests/Pest.php.
 */
class AdHocReport extends BaseReportController
{
    /** @var array{builder: Closure, columns: array<int, mixed>, configure: ?Closure, additional: ?Closure} */
    public static array $define;

    public function builder(): Builder
    {
        return (self::$define['builder'])();
    }

    public function configure(): void
    {
        $this->setReportTitle('Ad hoc');

        if (self::$define['configure'] !== null) {
            (self::$define['configure'])($this);
        }
    }

    public function columns(): array
    {
        return array_map(fn ($column) => clone $column, self::$define['columns']);
    }

    public function additionalQuery(Builder $builder): Builder
    {
        return self::$define['additional'] !== null ? (self::$define['additional'])($builder) : $builder;
    }
}
