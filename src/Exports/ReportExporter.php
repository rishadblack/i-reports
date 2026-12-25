<?php

namespace Rishadblack\IReports\Exports;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Maatwebsite\Excel\Excel;
use Maatwebsite\Excel\Facades\Excel as ExcelFacade;
use Rishadblack\IReports\BaseReportController;
use Rishadblack\IReports\Exceptions\ExportTooLarge;
use Rishadblack\IReports\Support\Runtime;
use Rishadblack\IReports\Views\Column;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Produces downloads or stored files for every export format.
 */
class ReportExporter
{
    public const FORMATS = ['csv', 'xlsx', 'pdf'];

    /** Rows of an Excel sheet (1,048,576) less the title block, headings and totals. */
    public const MAX_EXCEL_ROWS = 1048570;

    public function download(BaseReportController $report, string $format): Response|StreamedResponse|BinaryFileResponse
    {
        return match ($format) {
            'csv' => $this->csvResponse($report),
            'xlsx' => $this->excelResponse($report),
            'pdf' => $this->pdfResponse($report),
            default => throw new InvalidArgumentException("Unsupported export format [{$format}]"),
        };
    }

    /**
     * Write the export to a disk and return the stored path.
     *
     * Every export gets a folder of its own, so two exports in the same second never overwrite
     * each other. The file is finished locally first: a failed export leaves nothing half-written.
     *
     * @throws ExportTooLarge
     */
    public function store(BaseReportController $report, string $format, ?string $disk = null, ?string $directory = null): string
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException("Unsupported export format [{$format}]");
        }

        $disk ??= (string) config('i-reports.queue.disk', 'local');
        $directory = trim($directory ?? (string) config('i-reports.queue.path', 'i-reports/exports'), '/');
        $path = ($directory === '' ? '' : $directory.'/').strtolower((string) Str::ulid()).'/'.$report->getFileName().'.'.$format;

        return Runtime::during(function () use ($report, $format, $disk, $path): string {
            if ($this->usesLaravelExcel($report, $format)) {
                $stored = $format === 'csv'
                    ? ExcelFacade::store($this->viewExport($report), $path, $disk, Excel::CSV)
                    : ExcelFacade::store($this->excelExport($report), $path, $disk, Excel::XLSX);
            } else {
                $file = $this->temporaryFile($report, $format);

                try {
                    $stream = fopen($file, 'r');
                    $stored = $stream !== false && Storage::disk($disk)->put($path, $stream);

                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                } finally {
                    @unlink($file);
                }
            }

            if (! $stored) {
                throw new RuntimeException("The export could not be written to disk [{$disk}].");
            }

            return $path;
        });
    }

    /**
     * Remove the folder of a stored export once its file is gone. Only folders store() made.
     */
    public static function deleteEmptyFolder(string $disk, string $path): void
    {
        $folder = dirname($path);

        if (Str::isUlid(basename($folder)) && Storage::disk($disk)->allFiles($folder) === []) {
            Storage::disk($disk)->deleteDirectory($folder);
        }
    }

    /**
     * Generate the export into a local temporary file and return its path.
     */
    protected function temporaryFile(BaseReportController $report, string $format): string
    {
        $file = tempnam(sys_get_temp_dir(), 'i-reports-');

        if ($file === false) {
            throw new RuntimeException('No temporary file could be created for the export.');
        }

        try {
            if ($format === 'csv') {
                $handle = fopen($file, 'w');

                if ($handle === false) {
                    throw new RuntimeException('The temporary export file could not be opened.');
                }

                $this->writeCsv($report, $handle);
                fclose($handle);
            } elseif ($format === 'xlsx') {
                (new StreamedExcelWriter)->write($report, $file);
            } else {
                file_put_contents($file, $report->pdfContent());
            }
        } catch (Throwable $exception) {
            @unlink($file);

            throw $exception;
        }

        return $file;
    }

    /**
     * Laravel Excel converts report views and writes styled sheets, in memory. CSV and large
     * Excel files are written row by row instead.
     */
    protected function usesLaravelExcel(BaseReportController $report, string $format): bool
    {
        return match ($format) {
            'csv' => $report->usesViewForExports(),
            'xlsx' => $report->getExcelMode() === 'view' || ! $this->streamsExcel($report),
            default => false,
        };
    }

    protected function streamsExcel(BaseReportController $report): bool
    {
        $rows = $report->total();

        if ($rows > self::MAX_EXCEL_ROWS) {
            throw new ExportTooLarge(__('This report has :rows rows; an Excel sheet holds at most :limit. Export it as CSV instead.', ['rows' => number_format($rows), 'limit' => number_format(self::MAX_EXCEL_ROWS)]));
        }

        $threshold = (int) config('i-reports.excel_stream_threshold', 10000);

        return $threshold > 0 && $rows >= $threshold;
    }

    /*
    |--------------------------------------------------------------------------
    | CSV: streamed straight from the query, no spreadsheet library involved
    |--------------------------------------------------------------------------
    */

    public function csvResponse(BaseReportController $report): StreamedResponse|BinaryFileResponse
    {
        $fileName = $report->getFileName().'.csv';

        if ($report->usesViewForExports()) {
            return ExcelFacade::download($this->viewExport($report), $fileName, Excel::CSV, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->streamDownload(function () use ($report) {
            $handle = fopen('php://output', 'w');
            $this->writeCsv($report, $handle);
            fclose($handle);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function csvContent(BaseReportController $report): string
    {
        $handle = fopen('php://temp', 'w+');
        $this->writeCsv($report, $handle);
        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        return $content;
    }

    /**
     * @param  resource  $handle
     */
    protected function writeCsv(BaseReportController $report, $handle): void
    {
        $delimiter = (string) config('i-reports.csv.delimiter', ',');
        $columns = $report->getVisibleColumns('csv')->reject(fn (Column $column) => $column->isCustom() && $column->getFormat() === null && $column->getExportFormat() === null)->values();
        $cells = $columns->all();
        $chunkSize = max(100, (int) config('i-reports.export_chunk_size', 1000));

        if (config('i-reports.csv.bom', true)) {
            fwrite($handle, "\xEF\xBB\xBF");
        }

        if (config('i-reports.csv.title_rows', true)) {
            foreach (ExcelSheetStyler::titleRows($report->branding($report->total())) as $titleRow) {
                if ($titleRow[0] !== '') {
                    fputcsv($handle, [$this->csvCell($titleRow[0])], $delimiter, escape: '');
                }
            }

            fwrite($handle, "\n");
        }

        fputcsv($handle, $columns->map(fn (Column $column) => $column->getTitle())->all(), $delimiter, escape: '');

        foreach ($report->exportRows($chunkSize)->chunk($chunkSize) as $chunk) {
            $rows = $report->map(new Collection($chunk->all()));

            foreach ($rows as $row) {
                fputcsv($handle, array_map(fn (Column $column) => $this->csvCell($column->exportValue($row)), $cells), $delimiter, escape: '');
            }
        }

        $aggregates = $report->aggregates();

        if (count($aggregates) > 0) {
            $labelPlaced = false;

            fputcsv($handle, $columns->map(function (Column $column) use ($aggregates, &$labelPlaced) {
                if (array_key_exists($column->getName(), $aggregates)) {
                    return $this->csvCell($column->exportValue([$column->getColumnSelectName() => $aggregates[$column->getName()]]));
                }

                if (! $labelPlaced) {
                    $labelPlaced = true;

                    return 'Total';
                }

                return '';
            })->all(), $delimiter, escape: '');
        }
    }

    protected function csvCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    /*
    |--------------------------------------------------------------------------
    | Excel
    |--------------------------------------------------------------------------
    */

    public function excelResponse(BaseReportController $report): BinaryFileResponse
    {
        $fileName = $report->getFileName().'.xlsx';

        if ($this->usesLaravelExcel($report, 'xlsx')) {
            return ExcelFacade::download($this->excelExport($report), $fileName, Excel::XLSX);
        }

        return response()->download($this->temporaryFile($report, 'xlsx'), $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    public function excelExport(BaseReportController $report): object
    {
        if ($report->getExcelMode() === 'view') {
            return $this->viewExport($report);
        }

        return new QueryReportExport($report, 'xlsx');
    }

    /**
     * The report's Blade view converted to a sheet (Excel view mode, and CSV for view-based reports).
     */
    public function viewExport(BaseReportController $report): ReportExport
    {
        return (new ReportExport)
            ->setCurrentView($report->getViewName())
            ->setCurrentData($report->viewData(true));
    }

    /*
    |--------------------------------------------------------------------------
    | PDF
    |--------------------------------------------------------------------------
    */

    public function pdfResponse(BaseReportController $report): Response
    {
        return $report->pdfDownload();
    }
}
