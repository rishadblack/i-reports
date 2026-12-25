<?php

namespace Rishadblack\IReports\Support;

use Closure;

/**
 * Process-level preparation for report requests and exports.
 */
class Runtime
{
    /**
     * Turn off Laravel Debugbar for this request. Its view and model collectors keep a copy of
     * every rendered cell, which exhausts memory on large reports, and it would inject into exports.
     */
    public static function disableDebugbar(): void
    {
        if (app()->bound('debugbar') && is_object($debugbar = app('debugbar')) && method_exists($debugbar, 'disable')) {
            $debugbar->disable();
        }
    }

    /**
     * Raise the limits for a full export (print, PDF, Excel, CSV) served by a web request. The
     * limits go back when the request ends, so a long-lived process (Octane) keeps its own.
     */
    public static function prepareForExport(): void
    {
        self::disableDebugbar();

        $restore = self::raiseMemoryLimit();
        app()->terminating($restore);

        $timeLimit = (int) config('i-reports.export_time_limit', 0);

        // A console process (queue worker, scheduler, Octane) lives on after this export and
        // has its own timeout; set_time_limit() there would kill later, unrelated work.
        if ($timeLimit > 0 && ! self::isLongLived() && function_exists('set_time_limit')) {
            @set_time_limit($timeLimit);
        }
    }

    /**
     * Run an export with the raised memory limit and put every changed setting back afterwards.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $export
     * @return TReturn
     */
    public static function during(Closure $export): mixed
    {
        self::disableDebugbar();

        $restore = self::raiseMemoryLimit();

        try {
            return $export();
        } finally {
            $restore();
        }
    }

    public static function isLongLived(): bool
    {
        return app()->runningInConsole() || isset($_SERVER['LARAVEL_OCTANE']) || isset($_ENV['LARAVEL_OCTANE']);
    }

    /**
     * @return Closure(): void Restores the settings an export may change
     */
    protected static function raiseMemoryLimit(): Closure
    {
        $previous = (string) ini_get('memory_limit');
        $backtrackLimit = (string) ini_get('pcre.backtrack_limit');
        $wanted = config('i-reports.export_memory_limit');

        if (is_string($wanted) && $wanted !== '' && self::toBytes($wanted) > self::toBytes($previous)) {
            @ini_set('memory_limit', $wanted);
        }

        return function () use ($previous, $backtrackLimit): void {
            @ini_set('memory_limit', $previous);
            @ini_set('pcre.backtrack_limit', $backtrackLimit);
        };
    }

    public static function toBytes(string $value): int
    {
        $value = trim($value);

        if ($value === '-1') {
            return PHP_INT_MAX;
        }

        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => (int) $value,
        };
    }
}
