<?php

namespace Rishadblack\IReports\Traits;

use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Rishadblack\IReports\BaseReportController;
use Rishadblack\IReports\Helpers\RequestHelper;
use Rishadblack\IReports\Support\ReportContext;
use Rishadblack\IReports\Views\Filter;

/**
 * State and helpers shared by the report viewer. Use it to build a custom viewer component.
 */
trait WithReportViewer
{
    /** @var array<string, mixed> Values being edited in the filter dialog; the report does not use them until applied. */
    public array $filters = [];

    /** @var array<string, mixed> Filters the report is built with (Apply, or a live/change/blur filter). */
    #[Url(as: 'filters', except: [])]
    public array $applied_filters = [];

    #[Url(except: '')]
    public string $search = '';

    public string $export = '';

    #[Url(except: null)]
    public ?int $per_page = null;

    /** @var array<int, int> */
    #[Locked]
    public array $per_page_list = [];

    #[Url(except: 1)]
    public int $page = 1;

    public int $last_page = 1;

    public int $total = 0;

    #[Url(except: null)]
    public ?string $sort_field = null;

    #[Url(except: 'asc')]
    public string $sort_direction = 'asc';

    /** @var array<int, string> Column names switched off in the column picker. */
    #[Url(as: 'hidden', except: [])]
    public array $hidden_columns = [];

    /** False when the report never counts its rows (count mode "none"); total is then what is known so far. */
    #[Locked]
    public bool $total_known = true;

    /** The iframe URL and the state it shows. It stays the same until that state changes, so the iframe does not reload. */
    #[Locked]
    public string $frame_url = '';

    #[Locked]
    public string $frame_key = '';

    protected ?BaseReportController $reportInstance = null;

    /** Count again instead of using the cached total. */
    protected bool $freshTotals = false;

    /** Whether this request also changed properties, so the page itself is out of date. */
    protected bool $receivedUpdates = false;

    protected bool $totalsSynced = false;

    /**
     * Permission is checked on every request, not only when the viewer opens: it may have been
     * withdrawn while the page stayed open. On a new instance, because the browser's changes are
     * not applied yet and the report caches its columns and filters.
     */
    public function hydrateWithReportViewer(): void
    {
        $this->requestHelper()->storeGlobally();

        abort_unless(app($this->findReportClass($this->report))->authorize(), 403);
    }

    public function updatedWithReportViewer(): void
    {
        $this->receivedUpdates = true;
    }

    public function requestHelper(): RequestHelper
    {
        return new RequestHelper([
            'filters' => $this->applied_filters,
            'search' => $this->search,
            'export' => $this->export ?: 'view',
            'per_page' => $this->per_page,
            'page' => $this->page,
            'total' => $this->totalsSynced ? $this->total : null,
            'report' => $this->report,
            'sort_field' => $this->sort_field,
            'sort_direction' => $this->sort_direction,
            'hidden_columns' => $this->hidden_columns,
        ]);
    }

    #[Computed]
    public function reportUrl(): string
    {
        $this->syncTotals();

        $request = $this->requestHelper();
        $key = hash('sha256', (string) json_encode($request->toArray()));

        if ($this->frame_url === '' || $this->frame_key !== $key) {
            $this->frame_key = $key;
            $this->frame_url = route('i-reports.view', ['token' => $request->generateToken()]);
        }

        return $this->frame_url;
    }

    #[Computed]
    public function showingFrom(): int
    {
        return $this->total > 0 ? (($this->page - 1) * max(1, (int) $this->per_page) + 1) : 0;
    }

    #[Computed]
    public function showingTo(): int
    {
        return min($this->page * max(1, (int) $this->per_page), $this->total);
    }

    /**
     * @return array<int, Filter>
     */
    #[Computed]
    public function reportFilters(): array
    {
        return $this->getReportInstance()->getFilters();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function sortableColumns(): array
    {
        return $this->getReportInstance()->getColumns()
            ->filter(fn ($column) => $column->isSortable())
            ->map(fn ($column) => ['name' => $column->getName(), 'title' => $column->getTitle()])
            ->values()
            ->all();
    }

    /**
     * Run the COUNT once per request and clamp the page into range.
     */
    protected function syncTotals(): void
    {
        if ($this->totalsSynced) {
            return;
        }

        $report = $this->getReportInstance();
        $perPage = max(1, (int) $this->per_page);
        $this->total_known = $report->getCountMode() !== 'none';

        if ($this->total_known) {
            $this->total = $report->viewerTotal($this->freshTotals);
            $this->last_page = max(1, (int) ceil($this->total / $perPage));
            $this->page = max(1, min($this->page, $this->last_page));
        } else {
            $this->syncUncountedPage($report, $perPage);
        }

        $this->freshTotals = false;
        $this->totalsSynced = true;
    }

    /**
     * Without a count, look one row past the current page to know whether there is a next one.
     */
    protected function syncUncountedPage(BaseReportController $report, int $perPage): void
    {
        $this->page = max(1, $this->page);
        $rows = $report->countUpTo(($this->page - 1) * $perPage, $perPage + 1);

        if ($rows === 0 && $this->page > 1) {
            $this->page = 1;
            $rows = $report->countUpTo(0, $perPage + 1);
        }

        $this->total = ($this->page - 1) * $perPage + $rows;
        $this->last_page = $rows > $perPage ? $this->page + 1 : $this->page;
    }

    /**
     * Read everything again: a new count, and a new URL so the iframe reloads.
     */
    protected function refreshReport(): void
    {
        $this->totalsSynced = false;
        $this->freshTotals = true;
        $this->frame_key = '';
    }

    protected function updatePaginationInfo(): void
    {
        $this->refreshReport();
        $this->syncTotals();
    }

    protected function getReportInstance(): BaseReportController
    {
        $this->requestHelper()->storeGlobally();

        if ($this->reportInstance !== null) {
            return $this->reportInstance;
        }

        $reportClass = $this->findReportClass($this->report);

        return $this->reportInstance = app($reportClass);
    }

    protected function context(): ReportContext
    {
        return app(ReportContext::class);
    }
}
