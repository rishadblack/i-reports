<?php

use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Rishadblack\IReports\Exports\ReportExporter;

beforeEach(function () {
    seedCustomers();
    Storage::fake('exports');
});

function sheetOf(string $path): Worksheet
{
    return IOFactory::load(Storage::disk('exports')->path($path))->getActiveSheet();
}

it('writes the same cells streamed as with laravel excel', function () {
    Customer::create(['name' => '=1+1', 'city' => '0123', 'amount' => 12.5, 'joined_at' => '2024-03-01']);

    config()->set('i-reports.excel_stream_threshold', 0);
    $normal = sheetOf(app(ReportExporter::class)->store(openReport('customers', ['export' => 'xlsx']), 'xlsx', 'exports'));
    config()->set('i-reports.excel_stream_threshold', 1);
    $streamed = sheetOf(app(ReportExporter::class)->store(openReport('customers', ['export' => 'xlsx']), 'xlsx', 'exports'));

    $cells = fn ($sheet) => $sheet->rangeToArray('A5:'.$sheet->getHighestDataColumn().$sheet->getHighestDataRow(), null, false, true);

    expect($cells($streamed))->toEqual($cells($normal))
        ->and($streamed->getCell('A6')->getDataType())->toBe(DataType::TYPE_INLINE)
        ->and((string) $streamed->getCell('A6')->getValue())->toBe('=1+1')
        ->and((string) $streamed->getCell('B6')->getValue())->toBe('0123')
        ->and($streamed->getFreezePane())->toBe('A6')
        ->and($streamed->getAutoFilter()->getRange())->toBe($normal->getAutoFilter()->getRange());
});

it('downloads a streamed excel file', function () {
    config()->set('i-reports.excel_stream_threshold', 1);

    $response = $this->get(reportUrl(['export' => 'xlsx']))->assertOk()->assertDownload();

    expect(file_get_contents($response->baseResponse->getFile()->getPathname(), length: 2))->toBe('PK');
});

it('keeps memory flat for large csv and excel exports', function (string $format) {
    config()->set('i-reports.excel_stream_threshold', 1);

    foreach (range(1, 6) as $batch) {
        DB::table('customers')->insert(array_map(fn (int $number) => ['name' => "Customer {$batch}-{$number}", 'city' => 'Dhaka', 'amount' => $number], range(1, 1000)));
    }

    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $path = app(ReportExporter::class)->store(openReport('customers', ['export' => $format]), $format, 'exports');

    expect((memory_get_peak_usage() - $before) / 1048576)->toBeLessThan(24)
        ->and(Storage::disk('exports')->size($path))->toBeGreaterThan(50000);
})->with(['csv', 'xlsx']);

it('leaves no temporary file behind when an export fails', function () {
    $files = fn () => count(glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'i-r*.tmp') ?: []);
    $before = $files();
    config()->set('i-reports.pdf_max_rows', 1);

    expect(fn () => app(ReportExporter::class)->store(openReport('customers', ['export' => 'pdf']), 'pdf', 'exports'))->toThrow(Exception::class)
        ->and($files())->toBe($before)
        ->and(Storage::disk('exports')->allFiles())->toBeEmpty();
});

it('prints bangla text in a pdf with a font that has the letters', function () {
    Customer::create(['name' => 'রহিম উদ্দিন', 'city' => 'ঢাকা']);

    $pdf = openReport('customers', ['export' => 'pdf'])->pdfContent();

    expect($pdf)->toStartWith('%PDF')
        ->and(preg_match_all('#/BaseFont\s*/(\S+)#', $pdf, $fonts))->toBeGreaterThan(0)
        ->and(implode(' ', $fonts[1]))->toMatch('/bn|bengali|solaiman|freeserif/i');
});
