<?php

namespace Rishadblack\IReports\Http\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Rishadblack\IReports\BaseReportController;
use Rishadblack\IReports\Events\ReportExportUpdated;
use Rishadblack\IReports\Jobs\ExportReportJob;
use Rishadblack\IReports\Models\QueuedExport;
use Rishadblack\IReports\Models\ReportPreset;
use Rishadblack\IReports\Support\PageSetup;
use Rishadblack\IReports\Support\ReportContext;
use Rishadblack\IReports\Traits\HasReportClass;
use Rishadblack\IReports\Traits\WithReportViewer;
use Throwable;

/**
 * @property-read array<int, array{name: string, title: string}> $hideableColumns
 * @property-read array<int, array{name: string, title: string}> $sortableColumns
 * @property-read array<int, array<string, mixed>> $activeFilters
 * @property-read array<int, array<string, mixed>> $recentExports
 * @property-read string $reportUrl
 * @property-read string $reportHtml
 */
class ReportViewer extends Component
{
    use HasReportClass, WithReportViewer;

    #[Locked]
    public string $report = '';

    /** @var array<int, array<string, mixed>> */
    #[Locked]
    public array $filter_list = [];

    #[Locked]
    public ?string $filter_extended_view = null;

    #[Locked]
    public string $mode = 'inline';

    #[Locked]
    public bool $presets_enabled = false;

    #[Locked]
    public bool $exports_enabled = false;

    /** How the viewer learns about background export progress: poll or broadcast. */
    #[Locked]
    public string $realtime = 'poll';

    /** @var array<int, int> Ids of exports still pending at the last refresh. */
    #[Locked]
    public array $pending_export_ids = [];

    public string $preset_name = '';

    public string $export_message = '';

    public bool $show_filters = false;

    public function mount(string $report, ?string $mode = null, ?string $filter_extended_view = null): void
    {
        $this->report = $report;
        $this->mode = in_array($mode, ['iframe', 'inline'], true) ? $mode : (config('i-reports.viewer_mode') === 'iframe' ? 'iframe' : 'inline');
        $this->filter_extended_view = $filter_extended_view;
        $this->presets_enabled = (bool) config('i-reports.presets.enabled') && Auth::check();

        $reportInstance = $this->getReportInstance();

        abort_unless($reportInstance->authorize(), 403);

        $this->per_page_list = $reportInstance->getPaginationList();
        $this->per_page = in_array((int) $this->per_page, $this->per_page_list, true) ? (int) $this->per_page : $reportInstance->getPagination();
        $this->filter_list = collect($reportInstance->getFilters())->map(fn ($filter) => $filter->toArray())->values()->all();

        foreach ($this->filter_list as $filter) {
            if ($filter['default'] !== null && ! array_key_exists($filter['name'], $this->applied_filters)) {
                $this->applied_filters[$filter['name']] = $filter['default'];
            }
        }

        $this->filters = $this->applied_filters;

        $this->search = mb_substr(trim($this->search), 0, 255);
        $this->sort_direction = in_array($this->sort_direction, ['asc', 'desc'], true) ? $this->sort_direction : 'asc';

        if (count($this->hidden_columns) === 0) {
            $this->hidden_columns = $this->defaultHiddenColumns();
        } else {
            $this->updatedHiddenColumns();
        }

        $this->exports_enabled = (bool) config('i-reports.queue.enabled');
        $this->realtime = config('i-reports.queue.realtime') === 'broadcast' ? 'broadcast' : 'poll';
        $this->pending_export_ids = $this->pendingExportIds();
    }

    /**
     * In broadcast mode, signed-in users listen on their private channel for status changes.
     *
     * @return array<string, string>
     */
    protected function getListeners(): array
    {
        if ($this->realtime !== 'broadcast' || ! $this->exports_enabled || ! Auth::check()) {
            return [];
        }

        return ['echo-private:'.ReportExportUpdated::channelFor((string) Auth::id()).',.report-export.updated' => 'onExportUpdated'];
    }

    /**
     * A status change pushed over the socket.
     *
     * @param  array<string, mixed>  $payload
     */
    public function onExportUpdated(array $payload = []): void
    {
        if (($payload['report'] ?? $this->report) !== $this->report) {
            return;
        }

        $this->refreshExports();
        $this->renderExportsOnly();
    }

    /**
     * Render the exports tray and nothing else: no COUNT, no report query, no iframe reload.
     */
    protected function renderExportsOnly(): void
    {
        // Values typed but not submitted arrive with the action: then the report must follow. A
        // published view without the island still gets a full render.
        if ($this->receivedUpdates || ! in_array('exports', array_column($this->getIslands(), 'name'), true)) {
            return;
        }

        $this->skipRender();
        $this->renderIsland('exports');
    }

    /**
     * Livewire rebuilds missing island files (after view:clear) from the component's root view;
     * this island lives in a view the root view includes.
     */
    protected function regenerateIslandCacheFiles(): void
    {
        $path = view('i-reports::viewer.exports')->getPath();
        $compiler = app('blade.compiler');
        $compiled = $compiler->getCompiledPath($path);

        if (file_exists($compiled)) {
            @unlink($compiled);
        }

        $compiler->compile($path);
    }

    /**
     * Whether the browser should fall back to polling in broadcast mode (guests cannot join
     * private channels; the page decides at runtime whether window.Echo exists).
     */
    public function canListenForBroadcasts(): bool
    {
        return $this->realtime === 'broadcast' && Auth::check();
    }

    /*
    |--------------------------------------------------------------------------
    | Search, filters, reset
    |--------------------------------------------------------------------------
    */

    public function searchReport(): void
    {
        $this->search = mb_substr(trim($this->search), 0, 255);
        $this->refreshReport();
        $this->firstPage();
    }

    public function resetReport(): void
    {
        $this->reset(['filters', 'applied_filters', 'search', 'page', 'sort_field', 'sort_direction', 'export', 'export_message']);
        $this->per_page = $this->getReportInstance()->getPagination();
        $this->hidden_columns = $this->defaultHiddenColumns();
        $this->applyFilterDefaults();
        $this->updatePaginationInfo();
    }

    /*
    |--------------------------------------------------------------------------
    | Column picker
    |--------------------------------------------------------------------------
    */

    /**
     * Columns the user may show or hide, with their current state.
     *
     * @return array<int, array{name: string, title: string, visible: bool}>
     */
    #[Computed]
    public function hideableColumns(): array
    {
        return $this->getReportInstance()->getColumns()
            ->filter(fn ($column) => $column->isHideable())
            ->map(fn ($column) => [
                'name' => $column->getName(),
                'title' => $column->getTitle(),
                'visible' => ! in_array($column->getName(), $this->hidden_columns, true),
            ])
            ->values()
            ->all();
    }

    /**
     * Show or hide one column. The last visible column cannot be hidden.
     */
    public function toggleColumn(string $name): void
    {
        $hideable = array_column($this->hideableColumns, 'name');

        if (! in_array($name, $hideable, true)) {
            return;
        }

        if (in_array($name, $this->hidden_columns, true)) {
            $this->hidden_columns = array_values(array_diff($this->hidden_columns, [$name]));
        } else {
            $visibleCount = $this->getReportInstance()->getColumns()->reject(fn ($column) => $column->isHidden())->count() - count($this->hidden_columns);

            if ($visibleCount <= 1) {
                return;
            }

            $this->hidden_columns[] = $name;
        }

        unset($this->hideableColumns);
    }

    public function showAllColumns(): void
    {
        $this->hidden_columns = [];
        unset($this->hideableColumns);
    }

    /**
     * Keep only real, hideable column names when the browser sends hidden columns.
     */
    public function updatedHiddenColumns(): void
    {
        $hideable = array_column($this->hideableColumns, 'name');
        $this->hidden_columns = array_values(array_intersect(array_unique(array_filter($this->hidden_columns, 'is_string')), $hideable));
        unset($this->hideableColumns);
    }

    /**
     * @return array<int, string>
     */
    protected function defaultHiddenColumns(): array
    {
        return $this->getReportInstance()->getColumns()
            ->filter(fn ($column) => $column->isHiddenByDefault())
            ->map(fn ($column) => $column->getName())
            ->values()
            ->all();
    }

    /**
     * Remove one active filter (a chip's close button), and any filters that depend on it.
     */
    public function removeFilter(string $key): void
    {
        if ($key === '__search') {
            $this->search = '';
        } elseif ($key === '__sort') {
            $this->sort_field = null;
            $this->sort_direction = 'asc';
        } elseif (array_key_exists($key, $this->applied_filters) || array_key_exists($key, $this->filters)) {
            unset($this->applied_filters[$key], $this->filters[$key]);
            $this->clearDependents($key, applied: true);
        }

        $this->firstPage();
    }

    #[Computed]
    public function reportTitle(): string
    {
        return $this->getReportInstance()->getReportTitle();
    }

    /**
     * Active filters, search and sort as readable chips.
     *
     * @return array<int, array{key: string, label: string, value: string}>
     */
    #[Computed]
    public function activeFilters(): array
    {
        return $this->getReportInstance()->appliedFilters();
    }

    /**
     * Number of active filters (search and sort excluded), for the Filter button badge.
     */
    #[Computed]
    public function activeFilterCount(): int
    {
        return count(array_filter($this->activeFilters, fn (array $filter) => ! in_array($filter['key'], ['__search', '__sort'], true)));
    }

    /**
     * Page numbers to show around the current page; null marks a gap.
     *
     * @return array<int, int|null>
     */
    #[Computed]
    public function pageWindow(): array
    {
        $this->syncTotals();
        $last = $this->last_page;
        $pages = array_unique(array_filter([1, $last, ...range(max(1, $this->page - 2), min($last, $this->page + 2))]));
        sort($pages);

        $window = [];
        $previous = 0;

        foreach ($pages as $number) {
            if ($number - $previous > 1) {
                $window[] = null;
            }

            $window[] = $number;
            $previous = $number;
        }

        return $window;
    }

    public function goTo(int $page): void
    {
        $this->syncTotals();
        $this->page = max(1, min($page, $this->last_page));
        $this->lookAhead();
    }

    /**
     * Clear filters (the dialog's "Clear filters"): back to the defaults, applied at once.
     */
    public function filterReset(): void
    {
        $this->reset(['filters', 'applied_filters']);
        $this->applyFilterDefaults();
        $this->refreshReport();
        $this->firstPage();
    }

    /**
     * Apply the dialog's values to the report.
     */
    public function filterSubmit(): void
    {
        $this->applied_filters = $this->filters;
        $this->show_filters = false;
        $this->refreshReport();
        $this->firstPage();
        $this->dispatch('i-reports:filters-applied');
    }

    /**
     * Close the dialog without applying: the fields go back to the applied values.
     */
    public function discardFilters(): void
    {
        $this->filters = $this->applied_filters;
    }

    /**
     * Whether the dialog holds changes that are not applied yet.
     */
    #[Computed]
    public function hasPendingFilters(): bool
    {
        $normalise = fn (array $values): array => array_filter($values, fn ($value) => $value !== null && $value !== '' && $value !== []);

        return $normalise($this->filters) != $normalise($this->applied_filters);
    }

    public function updatedSearch(): void
    {
        $this->search = mb_substr(trim($this->search), 0, 255);
    }

    /**
     * A dialog value changed. Dependent filters are cleared. The report changes only for filters
     * that apply on change, blur or while typing (->onChange(), ->onBlur(), ->live()); others
     * wait for Apply.
     */
    public function updatedFilters(mixed $value, ?string $key = null): void
    {
        if ($key === null) {
            return;
        }

        $name = explode('.', $key)[0];
        $filter = collect($this->filter_list)->firstWhere('name', $name);
        $appliesNow = $filter !== null && ($filter['update'] ?? 'defer') !== 'defer';

        if ($appliesNow) {
            if (array_key_exists($name, $this->filters)) {
                $this->applied_filters[$name] = $this->filters[$name];
            } else {
                unset($this->applied_filters[$name]);
            }

            $this->page = 1;
        }

        $this->clearDependents($name, applied: $appliesNow);
    }

    /**
     * Clear the filters that depend on $parent, in the dialog and, when $applied, in the report.
     */
    protected function clearDependents(string $parent, bool $applied): void
    {
        foreach ($this->filter_list as $filter) {
            if (($filter['depends_on'] ?? null) === $parent) {
                $this->filters[$filter['name']] = null;

                if ($applied) {
                    unset($this->applied_filters[$filter['name']]);
                }

                $this->clearDependents($filter['name'], $applied);
            }
        }
    }

    protected function applyFilterDefaults(): void
    {
        foreach ($this->filter_list as $filter) {
            if ($filter['default'] !== null) {
                $this->filters[$filter['name']] = $filter['default'];
                $this->applied_filters[$filter['name']] = $filter['default'];
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Sorting
    |--------------------------------------------------------------------------
    */

    public function sortBy(string $field): void
    {
        $allowed = collect($this->sortableColumns)->pluck('name')->all();

        if (! in_array($field, $allowed, true)) {
            return;
        }

        if ($this->sort_field === $field) {
            $this->sort_direction = $this->sort_direction === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sort_field = $field;
            $this->sort_direction = 'asc';
        }

        $this->firstPage();
    }

    public function clearSort(): void
    {
        $this->sort_field = null;
        $this->sort_direction = 'asc';
        $this->firstPage();
    }

    public function updatedSortDirection(): void
    {
        $this->sort_direction = in_array($this->sort_direction, ['asc', 'desc'], true) ? $this->sort_direction : 'asc';
    }

    public function updatedSortField(): void
    {
        $allowed = collect($this->sortableColumns)->pluck('name')->all();

        if ($this->sort_field !== null && ! in_array($this->sort_field, $allowed, true)) {
            $this->sort_field = null;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Export
    |--------------------------------------------------------------------------
    */

    public function updatedExport(string $format): void
    {
        $this->exportAs($format);
    }

    /**
     * Export in the given format. For print and PDF, $pageSetup carries the export dialog's
     * paper, orientation, font size and scale; anything not allowed falls back to the defaults.
     *
     * @param  array<string, mixed>  $pageSetup
     */
    public function exportAs(string $format, array $pageSetup = []): void
    {
        $format = strtolower($format);

        if (! in_array($format, ['print', 'pdf', 'xlsx', 'csv'], true)) {
            $this->export = '';

            return;
        }

        $this->export = '';
        $rows = $this->exportRowCount();
        $pdfLimit = $this->getReportInstance()->getPdfMaxRows();

        if ($format === 'pdf' && $pdfLimit > 0 && $rows > $pdfLimit) {
            $this->export_message = BaseReportController::pdfTooLargeMessage($rows, $pdfLimit);
            $this->renderExportsOnly();

            return;
        }

        if ($this->shouldQueue($format, $rows)) {
            $this->queueExport($format, $pageSetup);

            return;
        }

        $token = $this->requestHelper()->setExport($format)->setTotal(null)->setPageSetup($this->resolvePageSetup($format, $pageSetup))->generateToken();
        $url = route('i-reports.view', ['token' => $token]);

        $this->js('window.open('.json_encode($url).', "_blank")');
        $this->dispatch('exportEvent', url: $url);

        if (! $this->receivedUpdates) {
            $this->skipRender();
        }
    }

    /**
     * Rows an export will hold. A report that never counts for the viewer is counted here only
     * when the number decides something.
     */
    protected function exportRowCount(): int
    {
        $report = $this->getReportInstance();

        if ($report->getCountMode() === 'none') {
            return config('i-reports.queue.enabled') || $report->getPdfMaxRows() > 0 ? $report->total() : 0;
        }

        $this->syncTotals();

        return $this->total;
    }

    /**
     * Generate the export in the background. With the exports table enabled, a tracking record
     * lets the viewer show its progress and a download button when it is ready.
     *
     * @param  array<string, mixed>  $pageSetup
     */
    public function queueExport(string $format, array $pageSetup = []): void
    {
        $format = strtolower($format);

        if (! in_array($format, ['pdf', 'xlsx', 'csv'], true)) {
            return;
        }

        $this->startExport($format, $this->requestHelper()->setPage(1)->setExport($format)->setTotal(null)->setPageSetup($this->resolvePageSetup($format, $pageSetup))->toArray());
    }

    /**
     * Try a failed export again, with the filters it was asked for.
     */
    public function retryExport(int $id): void
    {
        $failed = ! $this->exports_enabled ? null : QueuedExport::query()
            ->ownedBy(QueuedExport::currentOwner())
            ->where('report', $this->report)
            ->where('status', QueuedExport::FAILED)
            ->find($id);

        if ($failed === null) {
            return;
        }

        if ($this->startExport($failed->format, $failed->request)) {
            $failed->deleteWithFile();
            $this->forgetExports();
        }
    }

    /**
     * @param  array<string, mixed>  $request
     */
    protected function startExport(string $format, array $request): bool
    {
        $record = $this->exports_enabled ? $this->recordExport($format, $request) : null;

        if ($this->exports_enabled && $record === null) {
            $this->renderExportsOnly();

            return false;
        }

        try {
            ExportReportJob::dispatch($request, $format, Auth::id(), null, null, $record?->id);
        } catch (Throwable $exception) {
            // Still pending: the queue never took the job, so nothing would ever finish the record.
            if ($record?->fresh()?->isPending() !== true) {
                throw $exception;
            }

            report($exception);
            $record->markFailed(__('The export could not be started. Please try again.'));
            $this->export_message = __('Your :format export failed.', ['format' => strtoupper($format)]);
            $this->forgetExports();
            $this->renderExportsOnly();

            return true;
        }

        $this->export_message = __('Your :format is being prepared in the background. It will appear below when it is ready.', ['format' => strtoupper($format)]);
        $this->forgetExports();
        $this->dispatch('exportQueued', format: $format);

        // With a sync queue the job has already finished; report the outcome straight away.
        $this->announceFinishedExports($record ? [$record->id] : []);
        $this->pending_export_ids = $this->pendingExportIds();
        $this->renderExportsOnly();

        return true;
    }

    /**
     * The tracking record of a new export, or null (with a message) when the same export is already
     * on its way or the user has too many waiting. Locked per user, so a double click counts once.
     *
     * @param  array<string, mixed>  $request
     */
    protected function recordExport(string $format, array $request): ?QueuedExport
    {
        $owner = QueuedExport::currentOwner();

        return Cache::lock('i-reports:queue-export:'.sha1($owner), 10)->block(5, function () use ($owner, $format, $request): ?QueuedExport {
            QueuedExport::failStale($owner);

            $pending = QueuedExport::query()->ownedBy($owner)->whereIn('status', [QueuedExport::QUEUED, QueuedExport::PROCESSING])->get();
            $limit = (int) config('i-reports.queue.max_pending_per_user', 5);

            if ($pending->contains(fn (QueuedExport $export) => $export->report === $this->report && $export->format === $format && $this->comparableRequest($export->request) === $this->comparableRequest($request))) {
                $this->export_message = __('This :format is already being prepared.', ['format' => strtoupper($format)]);

                return null;
            }

            if ($limit > 0 && $pending->count() >= $limit) {
                $this->export_message = __('You already have :count exports waiting. Try again when one is ready.', ['count' => $pending->count()]);

                return null;
            }

            return QueuedExport::query()->create([
                'owner' => $owner,
                'report' => $this->report,
                'format' => $format,
                'status' => QueuedExport::QUEUED,
                'disk' => (string) config('i-reports.queue.disk', 'local'),
                'request' => $request,
            ]);
        });
    }

    /**
     * A request as text that is the same for the same values: some databases return JSON keys in
     * another order.
     *
     * @param  array<string, mixed>|null  $request
     */
    protected function comparableRequest(?array $request): string
    {
        $sort = function (array $values) use (&$sort): array {
            ksort($values);

            return array_map(fn (mixed $value): mixed => is_array($value) ? $sort($value) : $value, $values);
        };

        return (string) json_encode($sort($request ?? []));
    }

    protected function forgetExports(): void
    {
        unset($this->recentExports, $this->hasPendingExports);
    }

    /**
     * The current user's latest background exports of this report.
     *
     * @return array<int, array{id: int, format: string, status: string, created: string, size: string|null, error: string|null, url: string|null}>
     */
    #[Computed]
    public function recentExports(): array
    {
        if (! $this->exports_enabled) {
            return [];
        }

        $latest = fn () => QueuedExport::query()
            ->ownedBy(QueuedExport::currentOwner())
            ->where('report', $this->report)
            ->latest('id')
            ->limit(5)
            ->get();
        $exports = $latest();

        // A worker that crashed never reports back; the user would wait for ever.
        if ($exports->contains(fn (QueuedExport $export) => $export->isStale()) && QueuedExport::failStale(QueuedExport::currentOwner()) > 0) {
            $exports = $latest();
        }

        return $exports
            ->map(fn (QueuedExport $export) => [
                'id' => $export->id,
                'format' => $export->format,
                'status' => $export->status,
                'created' => $export->created_at?->diffForHumans() ?? '',
                'size' => $export->isReady() ? $export->humanSize() : null,
                'error' => $export->status === QueuedExport::FAILED ? $export->error : null,
                'url' => $export->isReady() ? route('i-reports.exports.download', ['export' => $export->id]) : null,
            ])
            ->all();
    }

    #[Computed]
    public function hasPendingExports(): bool
    {
        return collect($this->recentExports)->contains(fn (array $export) => in_array($export['status'], [QueuedExport::QUEUED, QueuedExport::PROCESSING], true));
    }

    /**
     * Polled while exports are pending; re-reads their status.
     */
    public function refreshExports(): void
    {
        $this->forgetExports();

        $this->announceFinishedExports($this->pending_export_ids);
        $this->pending_export_ids = $this->pendingExportIds();
    }

    /**
     * Tell the user about exports that were pending and have now finished, and fire a browser
     * event ("i-reports:export-ready" / "i-reports:export-failed") the app can hook a toast to.
     *
     * @param  array<int, int>  $previouslyPending
     */
    protected function announceFinishedExports(array $previouslyPending): void
    {
        foreach ($this->recentExports as $export) {
            if (! in_array($export['id'], $previouslyPending, true)) {
                continue;
            }

            if ($export['status'] === QueuedExport::READY) {
                $this->export_message = __('Your :format is ready. Download it below.', ['format' => strtoupper($export['format'])]);
                $this->dispatch('i-reports:export-ready', id: $export['id'], format: $export['format'], url: $export['url']);
            } elseif ($export['status'] === QueuedExport::FAILED) {
                $this->export_message = __('Your :format export failed.', ['format' => strtoupper($export['format'])]);
                $this->dispatch('i-reports:export-failed', id: $export['id'], format: $export['format']);
            }
        }
    }

    /**
     * @return array<int, int>
     */
    protected function pendingExportIds(): array
    {
        return collect($this->recentExports)
            ->filter(fn (array $export) => in_array($export['status'], [QueuedExport::QUEUED, QueuedExport::PROCESSING], true))
            ->pluck('id')
            ->values()
            ->all();
    }

    /**
     * Remove one of the user's exports (record and file).
     */
    public function dismissExport(int $id): void
    {
        if (! $this->exports_enabled) {
            return;
        }

        QueuedExport::query()->ownedBy(QueuedExport::currentOwner())->whereKey($id)->first()?->deleteWithFile();
        $this->forgetExports();
        $this->pending_export_ids = $this->pendingExportIds();
    }

    /**
     * Whether a format should run in the background for the current row count.
     */
    protected function shouldQueue(string $format, int $rows): bool
    {
        if (! config('i-reports.queue.enabled') || $format === 'print') {
            return false;
        }

        $thresholds = (array) config('i-reports.queue.thresholds', []);
        $threshold = (int) ($thresholds[$format] ?? config('i-reports.queue.threshold', 0));

        return $threshold > 0 && $rows >= $threshold;
    }

    /*
    |--------------------------------------------------------------------------
    | Pagination
    |--------------------------------------------------------------------------
    */

    public function updatedPerPage(mixed $value): void
    {
        $this->per_page = in_array((int) $value, $this->per_page_list, true) ? (int) $value : $this->getReportInstance()->getPagination();
        $this->firstPage();
    }

    public function updatedPage(mixed $value): void
    {
        $this->page = max(1, (int) $value);
    }

    public function goToPage(): void
    {
        $this->syncTotals();
        $this->page = max(1, min((int) $this->page, $this->last_page));
    }

    public function nextPage(): void
    {
        $this->syncTotals();

        if ($this->page < $this->last_page) {
            $this->page++;
            $this->lookAhead();
        }
    }

    /**
     * Without a count, whether there is a next page is only known for the page it was read for.
     */
    protected function lookAhead(): void
    {
        $this->totalsSynced = $this->total_known;
    }

    public function prevPage(): void
    {
        if ($this->page > 1) {
            $this->page--;
        }
    }

    public function firstPage(): void
    {
        $this->page = 1;
        $this->totalsSynced = false;
    }

    public function lastPage(): void
    {
        $this->syncTotals();
        $this->page = $this->last_page;
        $this->lookAhead();
    }

    /*
    |--------------------------------------------------------------------------
    | Presets
    |--------------------------------------------------------------------------
    */

    /**
     * @return array<int, array{id: int, name: string}>
     */
    #[Computed]
    public function presets(): array
    {
        if (! $this->presets_enabled) {
            return [];
        }

        return ReportPreset::query()
            ->forUser(Auth::id())
            ->where('report', $this->report)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (ReportPreset $preset) => ['id' => $preset->id, 'name' => $preset->name])
            ->all();
    }

    public function savePreset(): void
    {
        if (! $this->presets_enabled) {
            return;
        }

        $this->validate(['preset_name' => 'required|string|max:100']);

        ReportPreset::query()->updateOrCreate(
            ['user_id' => Auth::id(), 'report' => $this->report, 'name' => trim($this->preset_name)],
            ['state' => [
                'filters' => $this->applied_filters,
                'search' => $this->search,
                'sort_field' => $this->sort_field,
                'sort_direction' => $this->sort_direction,
                'per_page' => $this->per_page,
                'hidden_columns' => $this->hidden_columns,
            ]],
        );

        $this->preset_name = '';
        unset($this->presets);
    }

    public function applyPreset(int $presetId): void
    {
        if (! $this->presets_enabled) {
            return;
        }

        $preset = ReportPreset::query()->forUser(Auth::id())->where('report', $this->report)->find($presetId);

        if ($preset === null) {
            return;
        }

        $state = $preset->state ?? [];
        $this->applied_filters = is_array($state['filters'] ?? null) ? $state['filters'] : [];
        $this->filters = $this->applied_filters;
        $this->search = (string) ($state['search'] ?? '');
        $this->sort_field = $state['sort_field'] ?? null;
        $this->sort_direction = in_array($state['sort_direction'] ?? 'asc', ['asc', 'desc'], true) ? $state['sort_direction'] : 'asc';
        $this->updatedPerPage($state['per_page'] ?? $this->per_page);
        $this->updatedSortField();
        $this->hidden_columns = is_array($state['hidden_columns'] ?? null) ? $state['hidden_columns'] : $this->defaultHiddenColumns();
        $this->updatedHiddenColumns();
        $this->firstPage();
    }

    public function deletePreset(int $presetId): void
    {
        if (! $this->presets_enabled) {
            return;
        }

        ReportPreset::query()->forUser(Auth::id())->where('report', $this->report)->whereKey($presetId)->delete();
        unset($this->presets);
    }

    /*
    |--------------------------------------------------------------------------
    | Rendering
    |--------------------------------------------------------------------------
    */

    /**
     * The report body for inline mode. One COUNT and one SELECT per interaction.
     */
    #[Computed]
    public function reportHtml(): string
    {
        $this->syncTotals();

        $report = $this->getReportInstance();
        $context = app(ReportContext::class);
        $context->setRequestData(array_merge($this->requestHelper()->toArray(), ['export' => 'inline']));

        return $report->toHtml();
    }

    /**
     * Paper, orientation, font size and scale choices for the print/PDF export dialog.
     *
     * @return array{defaults: array{paper: string, orientation: string, font_size: float|null, scale: int}, papers: array<int, string>, orientations: array<int, string>, font_sizes: array<int, float>, scales: array<int, int>}
     */
    #[Computed]
    public function pageSetupOptions(): array
    {
        return PageSetup::options($this->getReportInstance());
    }

    public function pageSetupEnabled(): bool
    {
        return (bool) config('i-reports.page_setup.enabled', true);
    }

    /**
     * The validated page setup for print and PDF; empty for other formats.
     *
     * @param  array<string, mixed>  $pageSetup
     * @return array<string, mixed>
     */
    protected function resolvePageSetup(string $format, array $pageSetup): array
    {
        if (! in_array($format, ['print', 'pdf'], true) || $pageSetup === [] || ! $this->pageSetupEnabled()) {
            return [];
        }

        return PageSetup::resolve($this->getReportInstance(), $pageSetup)->toArray();
    }

    public function render(): View
    {
        $this->syncTotals();

        return view('i-reports::livewire.report-viewer', [
            'reportUrl' => $this->mode === 'iframe' ? $this->reportUrl : null,
            'reportHtml' => $this->mode === 'inline' ? $this->reportHtml : null,
            'exportOptions' => (array) config('i-reports.export_options', []),
        ]);
    }
}
