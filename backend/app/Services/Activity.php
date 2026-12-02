<?php

namespace App\Services;

use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes the activity log shown on the admin dashboard: what happened, who did it and to what.
 * Logging must never break the action being logged, so every failure here is swallowed.
 */
class Activity
{
    /**
     * @param  string  $action  short machine key, e.g. booking.paid, promo.created
     * @param  string|null  $actor  overrides the name shown; defaults to the signed-in user, else "Sistem"
     */
    public static function log(string $action, string $description, ?Model $subject = null, array $properties = [], string $level = 'info', ?string $actor = null): void
    {
        try {
            $user    = auth('sanctum')->user();
            $request = app()->runningInConsole() ? null : request();

            ActivityLog::create([
                'level'        => $level,
                'action'       => $action,
                'description'  => mb_substr($description, 0, 500),
                'user_id'      => $user?->id,
                'actor'        => $actor ?? $user?->name ?? 'Sistem',
                'subject_type' => $subject?->getMorphClass(),
                'subject_id'   => $subject?->getKey(),
                'properties'   => $properties ?: null,
                'ip'           => $request?->ip(),
            ]);
        } catch (\Throwable) {
            // e.g. table not migrated yet — never let the log stop real work
        }
    }

    public static function warning(string $action, string $description, ?Model $subject = null, array $properties = []): void
    {
        self::log($action, $description, $subject, $properties, 'warning');
    }

    public static function error(string $action, string $description, array $properties = []): void
    {
        self::log($action, $description, null, $properties, 'error');
    }
}
