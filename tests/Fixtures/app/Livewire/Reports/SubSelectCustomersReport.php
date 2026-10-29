<?php

namespace App\Livewire\Reports;

use App\Models\Country;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Rishadblack\IReports\BaseReportController;
use Rishadblack\IReports\Views\Column;
use Rishadblack\IReports\Views\Filter;

/**
 * A report whose builder adds a sub-select with a bound value (the country name, only when it is not "Nowhere"),
 * next to a filter with its own binding and a summed column.
 */
class SubSelectCustomersReport extends BaseReportController
{
    public function builder(): Builder
    {
        return Customer::query()
            ->select('customers.*')
            ->addSelect(['country_label' => Country::query()
                ->select('countries.name')
                ->whereColumn('countries.id', 'customers.country_id')
                ->where('countries.name', '!=', 'Nowhere')
                ->limit(1)]);
    }

    public function configure(): void
    {
        $this->setReportTitle('Customers with country');
        $this->setDefaultSort('customers.name');
    }

    /**
     * @return array<int, Column>
     */
    public function columns(): array
    {
        return [
            Column::make('Name', 'name'),
            Column::make('Country', 'country')->custom()->format(fn ($value, $row) => $row->country_label),
            Column::make('Amount', 'amount')->money('BDT')->sum(),
        ];
    }

    /**
     * @return array<int, Filter>
     */
    public function filters(): array
    {
        return [
            Filter::make('City', 'city')
                ->select(['Dhaka' => 'Dhaka', 'Khulna' => 'Khulna'])
                ->filter(fn (Builder $query, string $city) => $query->where('customers.city', $city)),
        ];
    }
}
