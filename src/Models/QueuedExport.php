<?php

namespace Rishadblack\IReports\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Rishadblack\IReports\Events\ReportExportUpdated;
use Rishadblack\IReports\Exceptions\ExportCancelled;
use Rishadblack\IReports\Exports\ReportExporter;
use Throwable;

/**
 * An export generated in the background: its status, owner and the stored file.
 *
 * @property int $id
 * @property string $owner
 * @property string $report
 * @property string $format
 * @property string $status
 * @property string $disk
 * @property string|null $path
 * @property string|null $file_name
 * @property int|null $size
 * @property array<string, mixed>|null $request
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class QueuedExport extends Model
{
    public const QUEUED = 'queued';

    public const PROCESSING = 'processing';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** Seconds between two heartbeats of a running export. */
    protected const HEARTBEAT_SECONDS = 15;

    /** Seconds without a heartbeat after which a running export no longer counts as alive. */
    protected const ALIVE_SECONDS = 60;

    /** @var array<string, array{0: string, 1: int, 2: string}> Config key, default seconds and message per status. */
    protected const STALE = [
        self::PROCESSING => ['stale_after', 900, 'The export stopped before it finished. Please try again.'],
        self::QUEUED => ['stale_queued_after', 86400, 'The export was never started. Is a queue worker running?'],
    ];

    protected $guarded = [];

    protected $casts = [
        'request' => 'array',
        'size' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function getTable(): string
    {
        return (string) config('i-reports.queue.table', 'i_reports_exports');
    }

    /**
     * Who may see and download an export: the signed-in user, or the browser session for guests.
     */
    public static function currentOwner(): string
    {
        if (Auth::check()) {
            return 'user:'.Auth::id();
        }

        return 'session:'.(app()->bound('session') ? session()->getId() : 'cli');
    }

    /**
     * @param  Builder<QueuedExport>  $query
     * @return Builder<QueuedExport>
     */
    public function scopeOwnedBy(Builder $query, string $owner): Builder
    {
        return $query->where('owner', $owner);
    }

    public function isPending(): bool
    {
        return in_array($this->status, [self::QUEUED, self::PROCESSING], true);
    }

    public function isReady(): bool
    {
        return $this->status === self::READY;
    }

    protected static function booted(): void
    {
        static::created(fn (QueuedExport $export) => $export->broadcastStatus());
    }

    /**
     * Tell the owner's browser about the new status (broadcast mode only). A broadcasting
     * failure (e.g. the socket server is down) is reported but never fails the export.
     */
    public function broadcastStatus(): void
    {
        if (config('i-reports.queue.realtime') !== 'broadcast' || ! str_starts_with($this->owner, 'user:')) {
            return;
        }

        try {
            event(new ReportExportUpdated($this));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function markProcessing(): void
    {
        $this->forceFill(['status' => self::PROCESSING, 'started_at' => now(), 'error' => null])->save();
        $this->broadcastStatus();
    }

    /**
     * Publish the finished file. False when the user removed the export in the meantime.
     */
    public function markReady(string $path): bool
    {
        if (! static::query()->whereKey($this->getKey())->exists()) {
            return false;
        }

        $this->forceFill([
            'status' => self::READY,
            'path' => $path,
            'file_name' => basename($path),
            'size' => Storage::disk($this->disk)->size($path),
            'error' => null,
            'finished_at' => now(),
        ])->save();
        $this->broadcastStatus();

        return true;
    }

    /**
     * Called while the export runs: shows it is still alive, and stops it when the user removed it.
     *
     * @throws ExportCancelled
     */
    public function heartbeat(): void
    {
        if ($this->updated_at !== null && $this->updated_at->gt(now()->subSeconds(self::HEARTBEAT_SECONDS))) {
            return;
        }

        $this->forceFill(['updated_at' => now()]);

        if (static::query()->whereKey($this->getKey())->update(['updated_at' => $this->updated_at]) === 0) {
            throw new ExportCancelled('The export was removed while it was being generated.');
        }

        $this->syncOriginalAttribute('updated_at');
    }

    public function isAlive(): bool
    {
        return $this->status === self::PROCESSING && $this->updated_at !== null && $this->updated_at->gt(now()->subSeconds(self::ALIVE_SECONDS));
    }

    /**
     * Waiting or running for longer than config allows without a sign of life.
     */
    public function isStale(): bool
    {
        [$key, $default] = self::STALE[$this->status] ?? [null, 0];
        $seconds = $key === null ? 0 : (int) config("i-reports.queue.{$key}", $default);

        return $seconds > 0 && $this->updated_at !== null && $this->updated_at->lt(now()->subSeconds($seconds));
    }

    /**
     * Mark exports failed that nothing works on any more: a worker that crashed or was killed never
     * reports back, and a queue without a worker never starts.
     */
    public static function failStale(?string $owner = null): int
    {
        $count = 0;

        foreach (self::STALE as $status => [$key, $default, $message]) {
            $seconds = (int) config("i-reports.queue.{$key}", $default);

            if ($seconds <= 0) {
                continue;
            }

            static::query()
                ->where('status', $status)
                ->where('updated_at', '<', now()->subSeconds($seconds))
                ->when($owner !== null, fn (Builder $query) => $query->where('owner', $owner))
                ->get()
                ->each(function (QueuedExport $export) use ($message, &$count): void {
                    $export->markFailed($message);
                    $count++;
                });
        }

        return $count;
    }

    public function markFailed(Throwable|string $error): void
    {
        $message = $error instanceof Throwable ? $error->getMessage() : $error;

        $this->forceFill(['status' => self::FAILED, 'error' => mb_substr($message, 0, 1000), 'finished_at' => now()])->save();
        $this->broadcastStatus();
    }

    /**
     * Delete the stored file together with the record.
     */
    public function deleteWithFile(): void
    {
        if ($this->path !== null && Storage::disk($this->disk)->exists($this->path)) {
            Storage::disk($this->disk)->delete($this->path);
            ReportExporter::deleteEmptyFolder($this->disk, $this->path);
        }

        $this->delete();
    }

    public function humanSize(): string
    {
        $size = (int) $this->size;

        return match (true) {
            $size >= 1048576 => number_format($size / 1048576, 1).' MB',
            $size >= 1024 => number_format($size / 1024, 0).' KB',
            default => $size.' B',
        };
    }
}
