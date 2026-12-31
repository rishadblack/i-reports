<?php

namespace App\Livewire\Reports;

use Illuminate\Database\Eloquent\Collection;

/**
 * The ad-hoc report with a map(): each row gets a `length`, the length of its name.
 */
class MappedAdHocReport extends AdHocReport
{
    public function map(Collection $collection): Collection
    {
        return $collection->each(fn ($row) => $row->setAttribute('length', strlen((string) $row->name)));
    }
}
