<?php

namespace Rishadblack\IReports\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Rishadblack\IReports\Events\ReportExportCompleted;
use Rishadblack\IReports\Exceptions\ExportCancelled;
use Rishadblack\IReports\Exceptions\ExportTooLarge;
use Rishadblack\IReports\Exceptions\ExportUserMissing;
use Rishadblack\IReports\Exports\ReportExporter;
use Rishadblack\IReports\Helpers\RequestHelper;
use Rishadblack\IReports\Models\QueuedExport;
use Rishadblack\IReports\Services\ReportResolver;
use Rishadblack\IReports\Support\ActingUser;
use Rishadblack\IReports\Support\ReportContext;
use Throwable;

/**
 * Generates an export in the background and stores it on a disk. When an export record id
 * is given, its status moves queued → processing → ready (or failed) for the viewer.
 */
class ExportReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    /** The guard the user was signed in with, so the job loads the same kind of user. */
    public ?string $guard = null;

    /**
     * @param  array<string, mixed>  $request  Report request as produced by RequestHelper::toArray()
     */
    public function __construct(
        public array $request,
        public string $format,
        public int|string|null $userId = null,
        public ?string $disk = null,
        public ?string $directory = null,
        public ?int $exportId = null,
    ) {
        $this->timeout = max(1, (int) config('i-reports.queue.timeout', 3600));
        $this->guard = $userId === null ? null : Auth::getDefaultDriver();

        $connection = config('i-reports.queue.connection');
        $queue = config('i-reports.queue.queue');

        if ($connection) {
            $this->onConnection($connection);
        }

        if ($queue) {
            $this->onQueue($queue);
        }
    }

    public function handle(ReportResolver $resolver, ReportExporter $exporter, ReportContext $context): void
    {
        $this->warnAboutRetryAfter();
        $record = $this->record();

        // The user removed the export before a worker reached it.
        if ($this->exportId !== null && $record === null) {
            return;
        }

        $record?->markProcessing();

        try {
            ActingUser::run($this->userId, fn () => $this->export($resolver, $exporter, $context, $record), $this->guard);
        } catch (ExportCancelled) {
            return;
        } catch (ExportUserMissing|ExportTooLarge $exception) {
            if ($record === null) {
                throw $exception;
            }

            $record->markFailed($exception);
        } finally {
            $context->reset();
        }
    }

    /**
     * @throws ExportCancelled|ExportTooLarge
     */
    protected function export(ReportResolver $resolver, ReportExporter $exporter, ReportContext $context, ?QueuedExport $record): void
    {
        $request = new RequestHelper($this->request);
        $request->setExport($this->format);
        $context->reset();
        $request->storeGlobally();

        $report = app($resolver->resolve($request->getReport()));

        if (! $report->authorize()) {
            $record?->markFailed('Not authorized to export this report.');

            return;
        }

        $report->publishToContext();

        if ($record !== null) {
            $context->onProgress(fn () => $record->heartbeat());
        }

        $disk = $this->disk ?? $record->disk ?? (string) config('i-reports.queue.disk', 'local');
        $path = $exporter->store($report, $this->format, $disk, $this->directory);

        if ($record !== null && ! $record->markReady($path)) {
            Storage::disk($disk)->delete($path);

            return;
        }

        ReportExportCompleted::dispatch($request->toArray(), $this->format, $disk, $path, $this->userId);
    }

    public function failed(?Throwable $exception): void
    {
        $record = $this->record();

        if ($record === null) {
            return;
        }

        // With a retry_after shorter than the export, a second worker picks the job up, exceeds the
        // attempts and lands here while the first worker is still writing the file. Leave it alone.
        $isSecondWorker = $exception instanceof MaxAttemptsExceededException && ! $exception instanceof TimeoutExceededException;

        if ($isSecondWorker && $record->isAlive()) {
            return;
        }

        $record->markFailed($exception ?? 'The export failed.');
    }

    /**
     * A queue connection that retries before the job's timeout hands a running export to a second
     * worker. Say so once a day in the log; the export itself is protected in failed().
     */
    protected function warnAboutRetryAfter(): void
    {
        $connection = $this->job?->getConnectionName();
        $retryAfter = $connection === null ? null : config("queue.connections.{$connection}.retry_after");

        if (! is_numeric($retryAfter) || (int) $retryAfter > $this->timeout || ! Cache::add('i-reports:retry-after-warning', true, 86400)) {
            return;
        }

        Log::warning("i-reports: queue connection [{$connection}] retries after {$retryAfter}s, but exports may run for {$this->timeout}s. Set retry_after above i-reports.queue.timeout.");
    }

    protected function record(): ?QueuedExport
    {
        return $this->exportId === null ? null : QueuedExport::query()->find($this->exportId);
    }
}
