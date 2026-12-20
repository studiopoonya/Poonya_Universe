<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Safety net for unpaid bookings when no queue worker is running (needs `schedule:run` in cron)
Schedule::call(fn () => \App\Models\Booking::expireStale())->everyMinute()->name('expire-stale-bookings');

// Manual QRIS codes past their time: count late payments, close the rest
Schedule::call(fn () => \App\Models\ManualCharge::closeExpired(app(\App\Services\PaymentGatewayService::class)))->everyFiveMinutes()->name('close-manual-qris')->withoutOverlapping();

// Keep a month of slots ready ahead (slots are also created on demand when a day is opened)
Schedule::command('slots:generate 30')->dailyAt('00:10')->name('generate-slots');

// Day-before reminder email to customers (confirmed + pay-at-studio)
Schedule::command('bookings:remind')->dailyAt('09:00')->name('booking-reminders');

// Day-after thank-you with a Google review link (only when turned on in Admin → Review Bisnis)
Schedule::command('bookings:ask-review')->dailyAt('10:00')->name('review-requests');

// Clean out expired admin login tokens
Schedule::command('sanctum:prune-expired --hours=24')->daily()->name('prune-tokens');

// Proof the scheduler (cron) is alive, read by /api/health for the uptime monitor
Schedule::call(fn () => \Illuminate\Support\Facades\Cache::put('heartbeat:scheduler', now()->timestamp, now()->addDay()))->everyMinute()->name('heartbeat');

// Daily database backup (keeps 14 days; emailed too if set in Admin → Backup)
Schedule::command('backup:run')->dailyAt('02:30')->name('database-backup')->withoutOverlapping();

// Attendance selfies are only kept for recent days
Schedule::call(fn () => \App\Models\Attendance::pruneOldPhotos())->dailyAt('03:30')->name('prune-attendance-photos');

// Keep the activity log from growing forever
Schedule::call(fn () => \App\Models\ActivityLog::where('created_at', '<', now()->subDays(180))->delete())->weekly()->name('prune-activity-log');
