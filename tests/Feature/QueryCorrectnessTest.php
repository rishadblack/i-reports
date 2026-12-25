<?php

use App\Models\Customer;
use App\Models\Note;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Rishadblack\IReports\Exports\ReportExporter;
use Rishadblack\IReports\Views\Column;
use Rishadblack\IReports\Views\Filter;

beforeEach(function () {
    $this->customers = seedCustomers();
});

/**
 * @return array<int, array{0: string, 1: string|null}>
 */
function namesWith(string $column, array $params = []): array
{
    $report = openReport('ad-hoc', $params);

    return $report->exportRows(2)->map(fn ($row) => [$row->name, $report->getColumnByName($column)->getValue($row)])->all();
}

it('shows every customer once whatever the relation finds', function (string $relation, string $field, array $expected) {
    ['alice' => $alice, 'bob' => $bob, 'charlie' => $charlie] = $this->customers;

    Profile::create(['customer_id' => $alice->id, 'phone' => 'alice-old', 'kind' => 'old']);
    Profile::create(['customer_id' => $alice->id, 'phone' => 'alice-new', 'kind' => 'active']);
    $gone = Profile::create(['customer_id' => $bob->id, 'phone' => 'bob-deleted']);
    $gone->delete();
    $bob->update(['profile_id' => $gone->id]);
    $charlie->update(['profile_id' => 2, 'referrer_id' => $alice->id]);

    Note::create(['notable_type' => Customer::class, 'notable_id' => $alice->id, 'body' => 'first']);
    Note::create(['notable_type' => Customer::class, 'notable_id' => $alice->id, 'body' => 'second']);
    Note::create(['notable_type' => 'Other', 'notable_id' => $bob->id, 'body' => 'not a customer note']);

    adHoc(fn () => Customer::query(), [
        Column::make('Name', 'name'),
        Column::make('Related', "{$relation}.{$field}")->searchable(),
    ], fn ($report) => $report->setDefaultSort('customers.name'));

    expect(namesWith("{$relation}.{$field}"))->toBe($expected)
        ->and(openReport()->total())->toBe(3);
})->with([
    'has one with several rows' => ['profile', 'phone', [['Alice', 'alice-old'], ['Bob', null], ['Charlie', null]]],
    'has one with a condition' => ['activeProfile', 'phone', [['Alice', 'alice-new'], ['Bob', null], ['Charlie', null]]],
    'latest of many' => ['latestProfile', 'phone', [['Alice', 'alice-new'], ['Bob', null], ['Charlie', null]]],
    'belongs to a soft-deleted row' => ['mainProfile', 'phone', [['Alice', null], ['Bob', null], ['Charlie', 'alice-new']]],
    'morph one of several types' => ['note', 'body', [['Alice', 'first'], ['Bob', null], ['Charlie', null]]],
    'the same table' => ['referrer', 'name', [['Alice', null], ['Bob', null], ['Charlie', 'Alice']]],
    'nested on the same table' => ['referrer.latestProfile', 'phone', [['Alice', null], ['Bob', null], ['Charlie', 'alice-new']]],
]);

it('totals exactly the rows it lists when additionalQuery narrows the report', function () {
    adHoc(fn () => Customer::query(), [
        Column::make('Name', 'name'),
        Column::make('Amount', 'amount')->money()->sum(),
    ], additional: fn (Builder $query) => $query->where('customers.city', 'Dhaka'));

    $report = openReport();

    expect($report->total())->toBe(2)
        ->and((float) $report->aggregates()['amount'])->toBe(175.0);
});

it('counts and totals a grouped report by its groups', function () {
    adHoc(fn () => Customer::query()->selectRaw('city, sum(amount) as amount')->groupBy('city')->havingRaw('sum(amount) > 200'), [
        Column::make('City', 'city')->custom()->format(fn ($value, $row) => $row->city),
    ]);

    expect(openReport()->total())->toBe(1);

    adHoc(fn () => Customer::query()->groupBy('customers.city', 'customers.amount')->havingRaw('sum(customers.amount) < 200'), [
        Column::make('City', 'city'),
        Column::make('Amount', 'amount')->sum(),
    ], additional: fn (Builder $query) => $query->reorder());

    $report = openReport();
    $report->exportBuilder();

    expect((float) $report->aggregates()['amount'])->toBe(175.0);
});

it('keeps the total of a relation column the user has hidden', function () {
    $this->customers['alice']->update(['referrer_id' => $this->customers['charlie']->id]);

    adHoc(fn () => Customer::query(), [
        Column::make('Name', 'name'),
        Column::make('Referrer amount', 'referrer.amount')->sum(),
    ]);

    expect((float) openReport('ad-hoc', ['hidden_columns' => ['referrer.amount']])->aggregates()['referrer.amount'])->toBe(100.0);
});

it('never repeats or skips a row between pages with equal sort values', function () {
    foreach (range(1, 40) as $number) {
        Customer::create(['name' => 'Same', 'city' => 'Sylhet', 'amount' => $number]);
    }

    adHoc(fn () => Customer::query(), [Column::make('Name', 'name')->sortable()]);

    $seen = [];

    foreach (range(1, 5) as $page) {
        $report = openReport('ad-hoc', ['sort_field' => 'name', 'sort_direction' => 'desc']);
        array_push($seen, ...$report->exportBuilder()->forPage($page, 10)->get()->pluck('id')->all());
    }

    expect($seen)->toHaveCount(43)->and(array_unique($seen))->toHaveCount(43);
});

it('keeps every group in one piece when the user sorts by another column', function () {
    adHoc(fn () => Customer::query(), [
        Column::make('City', 'city')->sortable(),
        Column::make('Amount', 'amount')->sortable(),
    ], fn ($report) => $report->setGroupBy('city'));

    $sorted = fn (array $params) => openReport('ad-hoc', $params)->exportRows(2)->map(fn ($row) => [$row->city, (float) $row->amount])->all();

    expect($sorted(['sort_field' => 'amount', 'sort_direction' => 'desc']))->toBe([['Dhaka', 100.0], ['Dhaka', 75.0], ['Khulna', 250.5]])
        ->and($sorted(['sort_field' => 'city', 'sort_direction' => 'desc'])[0][0])->toBe('Khulna');
});

it('finds text as typed: any case, and % and _ are ordinary characters', function (string $search, array $expected) {
    foreach (['100% cotton', '100 cotton', 'a_b', 'aXb', 'back\\slash'] as $name) {
        Customer::create(['name' => $name, 'city' => 'Sylhet']);
    }

    adHoc(fn () => Customer::query(), [Column::make('Name', 'name')->searchable()]);

    $filtered = Customer::query();
    Filter::make('Name', 'name')->text()->column('customers.name')->apply($filtered, $search);

    expect(openReport('ad-hoc', ['search' => $search])->exportRows(10)->pluck('name')->all())->toBe($expected)
        ->and($filtered->orderBy('id')->pluck('name')->all())->toBe($expected);
})->with([
    'percent' => ['100%', ['100% cotton']],
    'underscore' => ['a_b', ['a_b']],
    'backslash' => ['k\\s', ['back\\slash']],
    'case' => ['ALICE', ['Alice']],
]);

it('exports the rows in order without mixing up orWhere conditions', function () {
    adHoc(fn () => Customer::query()->where('customers.city', 'Khulna')->orWhere('customers.amount', '<', 80), [
        Column::make('Name', 'name'),
    ], fn ($report) => $report->setDefaultSort('customers.name', 'desc'));

    expect(openReport()->exportRows(1)->pluck('name')->all())->toBe(['Bob', 'Alice']);
});

it('reads relations only when something uses them', function () {
    adHoc(fn () => Customer::query(), [Column::make('Name', 'name'), Column::make('Country', 'country.name')]);

    DB::enableQueryLog();
    openReport()->exportRows(100)->all();
    $plain = count(DB::getQueryLog());

    adHoc(fn () => Customer::query(), [
        Column::make('Name', 'name'),
        Column::make('Country', 'country.name')->format(fn ($value, $row) => $row->country?->name),
    ]);

    DB::flushQueryLog();
    $rows = openReport()->exportRows(100)->all();

    expect($plain)->toBe(2)
        ->and(count(DB::getQueryLog()))->toBe(3)
        ->and($rows[0]->relationLoaded('country'))->toBeTrue();
});

it('stays inside the limit and offset of the report query', function () {
    foreach (range(1, 4) as $number) {
        Customer::create(['name' => "Extra {$number}", 'city' => 'Dhaka']);
    }

    adHoc(fn () => Customer::query()->orderBy('customers.id')->offset(1)->limit(3), [Column::make('Name', 'name')]);

    $page = function (int $number): array {
        $report = openReport('ad-hoc', ['per_page' => 2, 'page' => $number]);

        return $report->paginate($report->exportBuilder())->pluck('name')->all();
    };

    expect(openReport()->total())->toBe(3)
        ->and($page(1))->toBe(['Alice', 'Bob'])
        ->and($page(2))->toBe(['Extra 1'])
        ->and(openReport()->countUpTo(2, 5))->toBe(1)
        ->and(openReport()->exportRows(2)->pluck('name')->all())->toBe(['Alice', 'Bob', 'Extra 1']);

    config()->set('i-reports.print.split_after', 1);
    config()->set('i-reports.print.rows_per_part', 2);
    $this->get(reportUrl(['export' => 'print'], 'ad-hoc').'&part=2')->assertSee('Extra 1')->assertDontSee('Extra 2');
});

it('totals reports that select everything', function (Closure $builder, int $total) {
    adHoc($builder, [Column::make('Name', 'name'), Column::make('Country', 'country.name'), Column::make('Amount', 'amount')->sum()]);

    expect(openReport()->total())->toBe($total)
        ->and(openReport()->aggregates())->toHaveKey('amount');
})->with([
    'limited' => [fn () => Customer::query()->select('*')->orderBy('customers.id')->limit(2), 2],
    'distinct' => [fn () => Customer::query()->select('*')->distinct(), 3],
]);

it('groups by a relation column that is hidden', function () {
    adHoc(fn () => Customer::query(), [
        Column::make('Name', 'name'),
        Column::make('Nation', 'country.name')->hide(),
    ], fn ($report) => $report->setGroupBy('country.name'));

    expect(openReport()->exportRows(2)->pluck('name')->all())->toBe(['Charlie', 'Alice', 'Bob']);
    $this->get(reportUrl(['per_page' => 50], 'ad-hoc'))->assertOk()->assertSee('Bangladesh')->assertDontSee('Nation');
});

it('has no upper bound for the last date a database knows', function () {
    $query = Customer::query();
    Filter::make('Joined', 'joined')->dateRange()->column('customers.joined_at')->apply($query, ['from' => '2024-01-01', 'to' => '9999-12-31']);

    expect($query->count())->toBe(2);
});

it('quotes csv values so that they read back unchanged', function () {
    $name = 'a\\"b, c';
    Customer::query()->delete();
    Customer::create(['name' => $name, 'city' => 'Dhaka']);
    config()->set(['i-reports.csv.title_rows' => false, 'i-reports.csv.bom' => false]);
    adHoc(fn () => Customer::query(), [Column::make('Name', 'name'), Column::make('City', 'city')]);

    $lines = explode("\n", app(ReportExporter::class)->csvContent(openReport()));

    expect(str_getcsv($lines[1], ',', '"', ''))->toBe([$name, 'Dhaka']);
});
