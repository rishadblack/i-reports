<?php

use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Rishadblack\IReports\Exports\ChunkedReportWriter;
use Rishadblack\IReports\Exports\QueryReportExport;
use Rishadblack\IReports\Exports\ReportExporter;
use Rishadblack\IReports\Views\Column;

beforeEach(function () {
    seedCustomers();
    config(['i-reports.csv.title_rows' => false, 'i-reports.csv.bom' => false]);
});

function serialReport(?Closure $configure = null): void
{
    adHoc(fn () => Customer::query(), [
        Column::make('Name', 'name'),
        Column::make('Amount', 'amount')->money()->sum(),
    ], function ($report) use ($configure) {
        $report->setDefaultSort('customers.name');
        $configure && $configure($report);
    });
}

/** @return array<int, array<int, string>> */
function csvRows(): array
{
    return array_map(fn (string $line) => str_getcsv($line, escape: ''), array_filter(explode("\n", trim(app(ReportExporter::class)->csvContent(openReport('ad-hoc', ['export' => 'csv']))))));
}

it('has no row number column unless it is switched on', function () {
    serialReport();

    expect(openReport()->getColumns()->map->getName()->all())->toBe(['name', 'amount']);
});

it('numbers the rows in front of every report when the config says so, and a report can switch it off', function () {
    config(['i-reports.serial_column' => ['enabled' => true, 'title' => 'SL']]);
    serialReport();
    $first = openReport()->getColumns()->first();

    expect($first->isSerial())->toBeTrue()->and($first->getTitle())->toBe('SL')->and($first->isHideable())->toBeTrue();

    serialReport(fn ($report) => $report->setSerialColumn(false));
    expect(openReport()->getColumns()->contains(fn (Column $column) => $column->isSerial()))->toBeFalse();
});

it('counts on over the pages', function () {
    serialReport(fn ($report) => $report->setSerialColumn());

    $serials = fn (int $page) => openReport('ad-hoc', ['per_page' => 2, 'page' => $page])->viewData()['datas']->getCollection()->map(fn ($row) => $row->{Column::SERIAL})->all();

    expect($serials(1))->toBe([1, 2])->and($serials(2))->toBe([3]);
});

it('counts on over the chunks of CSV, Excel and print, and never writes "Total" under the row number', function () {
    config(['i-reports.export_chunk_size' => 1]);
    serialReport(fn ($report) => $report->setSerialColumn());
    $total = (float) Customer::query()->sum('amount');

    $rows = csvRows();
    expect(array_column($rows, 0))->toBe(['#', '1', '2', '3', ''])
        ->and($rows[4][1])->toBe('Total')->and((float) $rows[4][2])->toBe($total);

    $cells = array_slice(iterator_to_array((new QueryReportExport(openReport('ad-hoc', ['export' => 'xlsx'])))->generator(), false), -4);
    expect(array_map(fn (array $row) => $row[0] === null ? null : (int) $row[0], $cells))->toBe([1, 2, 3, null])->and($cells[3][1])->toBe('Total');

    $html = '';
    $report = openReport('ad-hoc', ['export' => 'print']);
    $report->publishToContext();
    (new ChunkedReportWriter)->tables($report, 'print', 1, function (string $part) use (&$html) {
        $html .= $part;
    }, continuous: true);
    preg_match_all('#<tr[^>]*><td[^>]*>([^<]*)</td>#', $html, $firstCells);
    expect($firstCells[1])->toBe(['1', '2', '3', '']);
});

it('totals a custom column from the select with its name, also with bound values and a filter', function () {
    adHoc(fn () => Customer::query()->select('customers.*')
        ->selectSub(DB::table('customers as twin')->selectRaw('twin.amount * ?', [2])->whereColumn('twin.id', 'customers.id'), 'double')
        ->where('customers.name', '<>', 'Bob'), [
            Column::make('Name', 'name'),
            Column::make('Amount', 'amount')->sum(),
            Column::make('Double', 'double')->custom()->format(fn ($value, $row) => 'x'.$row->double)->sum(fn ($value) => 'sum '.(float) $value),
        ]);
    $single = (float) Customer::query()->where('name', '<>', 'Bob')->sum('amount');
    $report = openReport();

    expect((float) $report->aggregates()['double'])->toBe($single * 2)
        ->and((float) $report->aggregates()['amount'])->toBe($single)
        ->and($report->getColumnByName('double')->formatAggregate($single * 2))->toBe('sum '.($single * 2))
        ->and((float) last(csvRows())[2])->toBe($single * 2);
});

it('totals a value that map() works out over every row, not only the page, and leaves it out above the limit', function () {
    $columns = [Column::make('Name', 'name'), Column::make('Length', 'length')->custom()->number(0)->sum(), Column::make('Never', 'never')->custom()->sum()];
    adHoc(fn () => Customer::query(), $columns);

    $expected = Customer::query()->pluck('name')->sum(fn ($name) => strlen($name));
    expect(openReport('mapped-ad-hoc', ['per_page' => 1])->aggregates())->toBe(['length' => $expected]);

    config(['i-reports.mapped_totals_max_rows' => 2]);
    expect(openReport('mapped-ad-hoc')->aggregates())->toBe([]);
});

it('totals SQL of its own for a value that format() works out, on a plain and a grouped report', function () {
    $half = fn (string $sql) => Column::make('Half', 'half')->custom()->format(fn ($value, $row) => $row->amount / 2)->sum(sql: $sql);
    $total = (float) Customer::query()->sum('amount');

    adHoc(fn () => Customer::query(), [Column::make('Name', 'name'), $half('customers.amount / 2.0')]);
    expect((float) openReport()->aggregates()['half'])->toBe($total / 2);

    adHoc(fn () => Customer::query()->selectRaw('city, sum(amount) as amount')->groupBy('city'), [Column::make('City', 'city')->custom()->format(fn ($value, $row) => $row->city), $half('amount / 2.0')]);
    expect((float) openReport()->aggregates()['half'])->toBe($total / 2);
});
