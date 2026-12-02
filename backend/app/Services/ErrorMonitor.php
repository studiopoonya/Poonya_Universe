<?php

namespace App\Services;

use App\Models\{Booking, Setting};
use Illuminate\Support\Facades\{Cache, Mail};

/**
 * Server errors land in the activity log (level "error"), and the admin gets an email —
 * at most once an hour for the same error, so a broken page can't flood the inbox.
 * Laravel only hands over real errors here: 404s, validation and login failures are skipped.
 */
class ErrorMonitor
{
    private static bool $busy = false;

    public static function enabled(): bool
    {
        return Setting::get('error_alerts_enabled', '1') === '1';
    }

    public static function report(\Throwable $e): void
    {
        if (self::$busy) return; // an error while reporting an error (e.g. mail down): don't loop
        self::$busy = true;

        try {
            $where   = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $e->getFile()) . ':' . $e->getLine();
            $request = app()->runningInConsole() ? null : request();
            $context = $request ? $request->method() . ' ' . $request->path() : 'console/queue';
            $message = mb_substr(class_basename($e) . ': ' . $e->getMessage(), 0, 300);

            Activity::error('system.error', "{$message} ({$where})", ['where' => $where, 'context' => $context]);

            $key = 'error-alert:' . md5(get_class($e) . $where);
            if (self::enabled() && Cache::add($key, true, now()->addHour()) && $to = Booking::studioRecipients()) {
                Mail::raw(
                    "Ada error di server " . config('app.name') . ":\n\n{$message}\n\nLokasi: {$where}\nSaat: {$context}\nWaktu: " . now()->format('d M Y H:i:s')
                        . "\n\nError yang sama tidak akan dikirim lagi selama 1 jam. Semua error tercatat di Admin → Log Aktivitas.",
                    fn ($m) => $m->to($to)->subject('⚠️ Error di ' . config('app.name') . ': ' . mb_substr(class_basename($e), 0, 60)),
                );
            }
        } catch (\Throwable) {
            // never make the original error worse
        } finally {
            self::$busy = false;
        }
    }
}
