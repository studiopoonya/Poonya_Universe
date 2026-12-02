<?php

namespace App\Http\Controllers;

use App\Services\DatabaseBackup;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\{Cache, DB};

/**
 * For an uptime monitor (e.g. UptimeRobot): 200 when everything that sends emails and
 * expires bookings is running, 503 otherwise — so a stopped queue worker or cron is noticed
 * before customers complain. Reveals only yes/no checks, nothing private.
 */
class HealthController extends Controller
{
    /** Queued emails older than this mean the worker isn't running. */
    private const QUEUE_STALE_MINUTES = 10;

    public function __invoke(): JsonResponse
    {
        $checks = [];

        try {
            DB::select('SELECT 1');
            $checks['database'] = true;
        } catch (\Throwable) {
            $checks['database'] = false;
        }

        if ($checks['database']) {
            // Only the database queue can be inspected; others are assumed fine
            $oldest = config('queue.default') === 'database'
                ? DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<', now()->subMinutes(self::QUEUE_STALE_MINUTES)->timestamp)->exists()
                : false;
            $checks['queue_worker'] = ! $oldest;
        }

        $beat = Cache::get('heartbeat:scheduler');
        $checks['scheduler'] = $beat !== null && now()->timestamp - (int) $beat < 5 * 60;

        $last = DatabaseBackup::list()[0]['created_at'] ?? null;
        $checks['backup_recent'] = $last !== null && now()->diffInHours(\Carbon\Carbon::parse($last)) < 36;

        // A missing backup alone isn't an outage worth paging about
        $ok = $checks['database'] && ($checks['queue_worker'] ?? false) && $checks['scheduler'];

        return response()->json(['status' => $ok ? 'ok' : 'degraded', 'checks' => $checks, 'time' => now()->toIso8601String()], $ok ? 200 : 503);
    }
}
