<?php

namespace Rishadblack\IReports\Support;

use Closure;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Facades\Auth;
use Rishadblack\IReports\Exceptions\ExportUserMissing;
use Throwable;

/**
 * Runs work as one user (or as a guest) and puts the previous state back afterwards.
 *
 * A queue worker keeps its auth guards between jobs, so a job must never rely on who is signed
 * in when it starts: that is the user of the job before it.
 */
class ActingUser
{
    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @param  string|null  $guard  The guard the user was signed in with; null keeps the default guard
     * @return TReturn
     *
     * @throws ExportUserMissing when the user no longer exists
     * @throws Throwable whatever $work throws
     */
    public static function run(int|string|null $userId, Closure $work, ?string $guard = null): mixed
    {
        $previousGuard = Auth::getDefaultDriver();

        if ($guard !== null && config("auth.guards.{$guard}") !== null) {
            Auth::shouldUse($guard);
        }

        $current = Auth::guard();
        $previousUser = $current->user();

        try {
            self::become($current, $userId);

            return $work();
        } finally {
            $previousUser !== null ? $current->setUser($previousUser) : self::forget($current);
            Auth::shouldUse($previousGuard);
        }
    }

    protected static function become(Guard $guard, int|string|null $userId): void
    {
        self::forget($guard);

        if ($userId === null) {
            return;
        }

        $user = method_exists($guard, 'getProvider') ? $guard->getProvider()->retrieveById($userId) : null;

        if ($user === null) {
            throw new ExportUserMissing('The user who asked for this export no longer exists.');
        }

        $guard->setUser($user);
    }

    protected static function forget(Guard $guard): void
    {
        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        }
    }
}
