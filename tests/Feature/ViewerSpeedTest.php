<?php

use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Rishadblack\IReports\Http\Livewire\ReportViewer;
use Rishadblack\IReports\Models\QueuedExport;
use Rishadblack\IReports\Views\Column;

beforeEach(function () {
    seedCustomers();
});

/**
 * @return array<int, string> Queries on the report's own table
 */
function reportQueries(Closure $work): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    DB::disableQueryLog();

    return collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'customers'))->values()->all();
}

it('polls export progress without touching the report', function (string $mode) {
    QueuedExport::create(['owner' => QueuedExport::currentOwner(), 'report' => 'customers', 'format' => 'csv', 'status' => 'processing', 'disk' => 'exports', 'request' => []]);
    $component = Livewire::test(ReportViewer::class, ['report' => 'customers', 'mode' => $mode]);

    $queries = reportQueries(fn () => $component->update(calls: [[
        'method' => 'refreshExports', 'params' => [], 'metadata' => ['type' => 'poll', 'island' => ['name' => 'exports', 'mode' => 'morph']],
    ]]));

    expect($queries)->toBe([])
        ->and($component->effects)->not->toHaveKey('html')
        ->and(exportsTray($component))->toContain('Preparing');
})->with(['inline', 'iframe']);

it('reuses the iframe url until the report changes', function () {
    $component = Livewire::test(ReportViewer::class, ['report' => 'customers', 'mode' => 'iframe']);
    $url = $component->get('frame_url');

    expect($component->call('$refresh')->get('frame_url'))->toBe($url)
        ->and($component->call('nextPage')->get('frame_url'))->not->toBe($url);

    $second = $component->get('frame_url');

    expect($component->call('searchReport')->get('frame_url'))->not->toBe($second);
});

it('counts once while the user pages, and again after a new search', function () {
    $component = Livewire::test(ReportViewer::class, ['report' => 'customers']);
    $counts = fn (Closure $work) => count(array_filter(reportQueries($work), fn (string $sql) => str_contains($sql, 'count(')));

    Customer::create(['name' => 'Dora', 'city' => 'Dhaka']);

    expect($counts(fn () => $component->call('nextPage')))->toBe(0)
        ->and($counts(fn () => $component->call('searchReport')))->toBe(1);

    $component->assertSet('total', 4);

    config()->set('i-reports.count.mode', 'exact');
    expect($counts(fn () => $component->call('nextPage')))->toBe(1);
});

it('does not share a cached count between users', function () {
    adHoc(fn () => Customer::query()->when(auth()->user()?->name === 'One', fn ($query) => $query->where('customers.city', 'Khulna')), [Column::make('Name', 'name')]);

    Livewire::test(ReportViewer::class, ['report' => 'ad-hoc'])->assertSet('total', 3);
    $this->actingAs(makeUser('One'));
    Livewire::test(ReportViewer::class, ['report' => 'ad-hoc'])->assertSet('total', 1);
});

it('pages without ever counting when the report asks for it', function () {
    adHoc(fn () => Customer::query(), [Column::make('Name', 'name')], fn ($report) => $report->setCountMode('none')->setPagination(2));

    $component = Livewire::test(ReportViewer::class, ['report' => 'ad-hoc'])
        ->assertSet('total_known', false)
        ->assertSet('last_page', 2)
        ->assertDontSee('of 3 results')
        ->call('nextPage')
        ->assertSet('page', 2)
        ->assertSet('last_page', 2)
        ->assertSee('Showing 3–3');

    $component->set('page', 9)->assertSet('page', 1);
});

it('writes column styles once instead of on every cell', function () {
    $html = $this->get(reportUrl())->assertOk()->getContent();

    expect(substr_count($html, 'text-align: right'))->toBeLessThanOrEqual(4)
        ->and($html)->toMatch('/<td class="ir-c\d+">/')
        ->and($html)->toMatch('/td\.ir-c\d+\.ir-c\d+\.ir-c\d+ \{ [^}]*text-align: right/');
});

it('keeps row-dependent styles on the cell and css inside the style element', function () {
    adHoc(fn () => Customer::query(), [
        Column::make('Name', 'name')->style('color: red;</style><script>alert(1)</script>'),
        Column::make('Amount', 'amount')->style(fn ($row) => $row?->amount > 200 ? 'color: green;' : ''),
    ]);

    $html = $this->get(reportUrl([], 'ad-hoc'))->assertOk()->getContent();

    expect($html)->not->toContain('<script>alert(1)')
        ->and($html)->toContain('color: green');
});
