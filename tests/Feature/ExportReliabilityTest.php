<?php

use App\Livewire\Reports\CustomersReport;
use App\Models\Customer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Rishadblack\IReports\Exceptions\ExportTooLarge;
use Rishadblack\IReports\Exceptions\ExportUserMissing;
use Rishadblack\IReports\Exports\ReportExporter;
use Rishadblack\IReports\Helpers\RequestHelper;
use Rishadblack\IReports\Http\Livewire\ReportViewer;
use Rishadblack\IReports\Jobs\ExportReportJob;
use Rishadblack\IReports\Models\QueuedExport;
use Rishadblack\IReports\Views\Column;

beforeEach(function () {
    seedCustomers();
    Storage::fake('exports');
});

function pendingExport(array $attributes = []): QueuedExport
{
    return QueuedExport::create($attributes + ['owner' => QueuedExport::currentOwner(), 'report' => 'customers', 'format' => 'csv', 'status' => QueuedExport::QUEUED, 'disk' => 'exports', 'request' => []]);
}

it('runs every queued export as its own user, never as the user of the job before', function () {
    $alice = makeUser('Alice');
    $bob = makeUser('Bob');

    adHoc(fn () => Customer::query()->where('customers.name', Auth::user()?->name ?? 'Charlie'), [Column::make('Name', 'name')]);
    $request = (new RequestHelper(['report' => 'ad-hoc']))->toArray();

    ExportReportJob::dispatchSync($request, 'csv', $alice->id, 'exports', 'alice');
    ExportReportJob::dispatchSync($request, 'csv', $bob->id, 'exports', 'bob');
    ExportReportJob::dispatchSync($request, 'csv', null, 'exports', 'guest');

    $content = fn (string $folder) => Storage::disk('exports')->get(Storage::disk('exports')->allFiles($folder)[0]);

    expect($content('alice'))->toContain('Alice')->not->toContain('Bob')
        ->and($content('bob'))->toContain('Bob')->not->toContain('Alice')
        ->and($content('guest'))->toContain('Charlie')->not->toContain('Alice')->not->toContain('Bob')
        ->and(Auth::check())->toBeFalse();
});

it('fails instead of exporting as nobody when the user was deleted', function () {
    expect(fn () => ExportReportJob::dispatchSync((new RequestHelper(['report' => 'customers']))->toArray(), 'csv', 999, 'exports'))
        ->toThrow(ExportUserMissing::class)
        ->and(Storage::disk('exports')->allFiles())->toBeEmpty();
});

it('stores exports of the same second side by side', function (string $format) {
    $this->freezeTime();
    $paths = collect(range(1, 2))->map(fn () => app(ReportExporter::class)->store(openReport('customers', ['export' => $format]), $format, 'exports', 'same'));

    expect($paths->unique())->toHaveCount(2);
    Storage::disk('exports')->assertExists($paths->all());
})->with(['csv', 'xlsx', 'pdf']);

it('leaves the limits of a long-running worker as they were', function () {
    $before = [ini_get('memory_limit'), ini_get('max_execution_time'), ini_get('pcre.backtrack_limit')];
    config()->set('i-reports.export_memory_limit', '3000M');

    app(ReportExporter::class)->store(openReport('customers', ['export' => 'pdf']), 'pdf', 'exports', 'limits');

    expect([ini_get('memory_limit'), ini_get('max_execution_time'), ini_get('pcre.backtrack_limit')])->toBe($before);
});

it('fails exports a dead worker left behind and lets the user try again', function () {
    Queue::fake();
    $request = (new RequestHelper(['report' => 'customers', 'filters' => ['city' => 'Khulna']]))->toArray();
    $stuck = pendingExport(['status' => QueuedExport::PROCESSING, 'request' => $request]);
    QueuedExport::query()->whereKey($stuck->id)->update(['updated_at' => now()->subSeconds(901)]);

    $component = Livewire::test(ReportViewer::class, ['report' => 'customers'])->assertSee('Failed')->assertSee('Try again');

    expect($stuck->refresh()->status)->toBe(QueuedExport::FAILED);

    $component->call('retryExport', $stuck->id);
    $retried = QueuedExport::sole();

    expect($retried->id)->not->toBe($stuck->id)
        ->and($retried->status)->toBe(QueuedExport::QUEUED)
        ->and($retried->request['filters']['city'])->toBe('Khulna');
    Queue::assertPushed(ExportReportJob::class, 1);
});

it('does not retry an export of somebody else', function () {
    Queue::fake();
    $foreign = pendingExport(['owner' => 'session:other', 'status' => QueuedExport::FAILED]);

    Livewire::test(ReportViewer::class, ['report' => 'customers'])->call('retryExport', $foreign->id);

    Queue::assertNothingPushed();
    expect($foreign->fresh())->not->toBeNull();
});

it('queues the same export once and limits how many may wait', function () {
    Queue::fake();
    config()->set('i-reports.queue.max_pending_per_user', 2);

    $component = Livewire::test(ReportViewer::class, ['report' => 'customers'])->call('queueExport', 'csv')->call('queueExport', 'csv');
    expect(QueuedExport::count())->toBe(1)
        ->and($component->get('export_message'))->toContain('already being prepared');

    $component->call('queueExport', 'pdf')->call('queueExport', 'xlsx');
    expect(QueuedExport::count())->toBe(2)
        ->and($component->get('export_message'))->toContain('already have 2 exports');
});

it('checks permission on every request of an open viewer', function () {
    $component = Livewire::test(ReportViewer::class, ['report' => 'customers']);

    CustomersReport::$authorized = false;

    try {
        $component->call('nextPage')->assertForbidden();
    } finally {
        CustomersReport::$authorized = true;
    }
});

it('refuses a pdf nobody could open and points to excel', function () {
    config()->set('i-reports.pdf_max_rows', 2);

    expect(fn () => app(ReportExporter::class)->store(openReport('customers', ['export' => 'pdf']), 'pdf', 'exports'))->toThrow(ExportTooLarge::class);

    $this->get(reportUrl(['export' => 'pdf']))->assertStatus(422);

    $component = Livewire::test(ReportViewer::class, ['report' => 'customers'])->call('exportAs', 'pdf')->assertNotDispatched('exportEvent');
    expect(exportsTray($component))->toContain('Use Excel or CSV');
});

it('removes the folder of an export with its file', function () {
    $path = app(ReportExporter::class)->store(openReport('customers', ['export' => 'csv']), 'csv', 'exports', 'keep');
    Storage::disk('exports')->put('keep/other.txt', 'x');

    pendingExport(['status' => QueuedExport::READY, 'path' => $path])->deleteWithFile();

    expect(Storage::disk('exports')->allFiles())->toBe(['keep/other.txt'])
        ->and(Storage::disk('exports')->directories('keep'))->toBeEmpty();
});

it('does not take a different request for a duplicate', function () {
    Queue::fake();
    $component = Livewire::test(ReportViewer::class, ['report' => 'customers']);

    foreach (['0', '00', '0'] as $search) {
        $component->set('search', $search)->call('queueExport', 'csv');
    }

    expect(QueuedExport::count())->toBe(2);
    $component->assertSet('export_message', 'This CSV is already being prepared.');
});

it('fails an export the queue did not take, so it can be asked for again', function () {
    config()->set('queue.connections.down', ['driver' => 'database', 'table' => 'missing_jobs', 'queue' => 'default', 'retry_after' => 90]);
    config()->set('i-reports.queue.connection', 'down');

    $component = Livewire::test(ReportViewer::class, ['report' => 'customers'])->call('queueExport', 'csv');

    expect(QueuedExport::sole()->status)->toBe(QueuedExport::FAILED)
        ->and(exportsTray($component))->toContain('Try again');

    config()->set('i-reports.queue.connection', null);
    $component->call('retryExport', QueuedExport::sole()->id);

    expect(QueuedExport::sole()->status)->toBe(QueuedExport::READY);
});

it('leaves no temporary folder behind when a streamed excel export stops', function () {
    config()->set('i-reports.excel_stream_threshold', 1);
    adHoc(fn () => Customer::query(), [Column::make('Name', 'name')->format(fn () => throw new RuntimeException('stopped'))]);
    $folders = fn (): array => glob(sys_get_temp_dir().'/xlsx*', GLOB_ONLYDIR) ?: [];
    $before = $folders();

    expect(fn () => app(ReportExporter::class)->store(openReport(), 'xlsx', 'exports'))->toThrow(RuntimeException::class, 'stopped')
        ->and(array_diff($folders(), $before))->toBe([]);
});

it('exports a large report titled History to excel', function () {
    config()->set('i-reports.excel_stream_threshold', 1);
    adHoc(fn () => Customer::query(), [Column::make('Name', 'name')], fn ($report) => $report->setReportTitle('History'));

    expect(app(ReportExporter::class)->store(openReport(), 'xlsx', 'exports'))->toEndWith('.xlsx');
});
