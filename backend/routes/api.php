<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\{AttendanceKioskController, AuthController, BookingController, ManageBookingController, SlotController, StudioController};
use App\Http\Controllers\Admin;
use App\Http\Controllers\Webhook\PaymentWebhookController;
use App\Models\Setting;

// ── Public ──────────────────────────────────────────────────────────
// What the checkout needs to know (only public values: never a secret key)
Route::get('settings', fn () => response()->json([
    'payment_gateway'     => \App\Services\PaymentGatewayService::provider(),
    'midtrans_client_key' => \App\Services\PaymentGatewayService::midtransClientKey(), // never a server key
    'midtrans_snap_url'   => \App\Services\PaymentGatewayService::midtransSnapJs(),
]));

// Real social proof for the homepage (replaces a hardcoded "200+" claim)
Route::get('stats', fn () => response()->json([
    'sessions_this_week' => (int) \App\Models\Booking::where('status', 'confirmed')
        ->whereHas('slot', fn ($q) => $q->whereBetween('date', [now()->startOfWeek()->toDateString(), now()->endOfWeek()->toDateString()]))
        ->sum('sessions'),
]));

// Uptime monitor: 200 when database, queue worker and scheduler are all running
Route::get('health', \App\Http\Controllers\HealthController::class)->middleware('throttle:30,1');

// Add-ons, cancellation rules and referral info for the booking form
Route::get('booking-extras', [BookingController::class, 'extras']);

Route::get('studios',          [StudioController::class, 'index']);
Route::get('studios/{studio}', [StudioController::class, 'show']);
Route::get('slots/available',  [SlotController::class, 'available']);
Route::get('bookings/{booking}/status', [BookingController::class, 'status']);
Route::get('bookings/order/{orderId}',  [BookingController::class, 'showByOrder']);
Route::get('quote', [BookingController::class, 'quote'])->middleware('throttle:30,1');

// Customer self-service: Order ID + email (throttled against guessing)
Route::post('bookings/lookup',     [ManageBookingController::class, 'lookup'])->middleware('throttle:10,1');
Route::post('bookings/reschedule', [ManageBookingController::class, 'reschedule'])->middleware('throttle:10,1');
Route::post('bookings/receipt',    [ManageBookingController::class, 'receipt'])->middleware('throttle:10,1');
Route::post('bookings/cancel',     [ManageBookingController::class, 'cancel'])->middleware('throttle:10,1');
Route::post('bookings/pay-online', [BookingController::class, 'payOnline'])->middleware('throttle:bookings');

// Auth (admin/staff only — accounts are created from the Accounts page, no public sign-up)
Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('auth/two-factor', [AuthController::class, 'twoFactorLogin'])->middleware('throttle:login');

// Guest booking — throttled so nobody can script-lock every slot
Route::post('bookings', [BookingController::class, 'store'])->middleware('throttle:bookings');

// Clock-in page on the studio tablet (needs the token of a registered tablet, not a login)
Route::middleware('throttle:attendance')->group(function () {
    Route::get('attendance/kiosk',  [AttendanceKioskController::class, 'index']);
    Route::post('attendance/clock', [AttendanceKioskController::class, 'clock']);
});

// ── Authenticated ────────────────────────────────────────────────────
Route::middleware('auth:sanctum')->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('auth/me',      [AuthController::class, 'me']);

    Route::post('auth/two-factor/setup',   [AuthController::class, 'twoFactorSetup']);
    Route::post('auth/two-factor/confirm', [AuthController::class, 'twoFactorConfirm'])->middleware('throttle:10,1');
    Route::delete('auth/two-factor',       [AuthController::class, 'twoFactorDisable'])->middleware('throttle:10,1');
});

// ── Admin (staff + admin) ────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'admin'])
    ->prefix('admin')
    ->group(function () {
        Route::get('dashboard', [Admin\DashboardController::class, 'stats']);

        // Bell in the admin panel: payments and customer actions (staff need the Bookings page)
        Route::middleware('permission:bookings')->group(function () {
            Route::get('notifications',       [Admin\NotificationController::class, 'index']);
            Route::post('notifications/read', [Admin\NotificationController::class, 'read']);
        });

        // Each group matches a page that can be ticked per staff account
        Route::middleware('permission:bookings')->group(function () {
            Route::get('bookings',                    [Admin\BookingController::class, 'index']);
            Route::get('bookings/export',             [Admin\BookingController::class, 'export']);
            Route::get('bookings/calendar',           [Admin\BookingController::class, 'calendar']);
            Route::patch('bookings/{booking}/check-in', [Admin\BookingController::class, 'checkIn']);
            Route::get('bookings/{booking}',          [Admin\BookingController::class, 'show']);
            Route::patch('bookings/{booking}/cancel', [Admin\BookingController::class, 'cancel']);
            Route::patch('bookings/{booking}/confirm',[Admin\BookingController::class, 'confirm']);
            Route::patch('bookings/{booking}/refunded', [Admin\BookingController::class, 'markRefunded']);
            Route::get('bookings/{booking}/receipt',    [Admin\BookingController::class, 'receipt']);
        });

        Route::middleware('permission:studios')->group(function () {
            Route::apiResource('studios', Admin\StudioController::class)->except(['show']);

            Route::get('slots',                  [Admin\SlotController::class, 'index']);
            Route::post('slots/generate',        [Admin\SlotController::class, 'generate']);
            Route::patch('slots/{slot}/block',   [Admin\SlotController::class, 'block']);
            Route::patch('slots/{slot}/unblock', [Admin\SlotController::class, 'unblock']);

            Route::apiResource('addons', Admin\AddonController::class)->except(['show']);

            Route::get('schedule',                              [Admin\ScheduleController::class, 'index']);
            Route::put('schedule/hours',                        [Admin\ScheduleController::class, 'updateHours']);
            Route::get('schedule/slots',                        [Admin\ScheduleController::class, 'slots']);
            Route::post('schedule/closed-dates',                [Admin\ScheduleController::class, 'addClosedDate']);
            Route::delete('schedule/closed-dates/{closedDate}', [Admin\ScheduleController::class, 'removeClosedDate']);
        });

        Route::middleware('permission:promos')->group(function () {
            Route::apiResource('promo-codes', Admin\PromoCodeController::class)->except(['show']);
            Route::get('referral', [Admin\ReferralController::class, 'index']);
            Route::put('referral', [Admin\ReferralController::class, 'update']);
        });

        // QRIS codes the team makes for things outside a booking (this page is shown to customers)
        Route::middleware('permission:manual_qris')->group(function () {
            Route::post('manual-qris',          [Admin\ManualQrisController::class, 'store'])->middleware('throttle:20,1');
            Route::get('manual-qris/latest',    [Admin\ManualQrisController::class, 'latest']);
            Route::get('manual-qris/{orderId}', [Admin\ManualQrisController::class, 'show']);
        });

        // Every payment in one list (team only)
        Route::middleware('permission:transactions')->group(function () {
            Route::get('transactions', [Admin\TransactionController::class, 'index']);
        });

        Route::middleware('permission:reports')->group(function () {
            Route::get('reports/finance',        [Admin\ReportController::class, 'finance']);
            Route::get('reports/finance/export', [Admin\ReportController::class, 'export']);
        });

        Route::middleware('permission:settings')->group(function () {
            Route::get('settings', [Admin\SettingController::class, 'index']);
            Route::put('settings', [Admin\SettingController::class, 'update']);
        });
    });

// ── Admin only ───────────────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'admin.only'])
    ->prefix('admin')
    ->group(function () {
        // "Tes Pembayaran" in Settings: a tiny real charge through the active gateway
        Route::post('payment-test',          [Admin\PaymentTestController::class, 'store'])->middleware('throttle:10,1');
        Route::get('payment-test/{orderId}', [Admin\PaymentTestController::class, 'show']);

        // Admin only: staff must not be able to correct their own hours
        Route::prefix('attendance')->controller(Admin\AttendanceController::class)->group(function () {
            Route::get('day',          'day');
            Route::get('recap',        'recap');
            Route::get('recap/export', 'export');
            Route::get('records/{attendance}/photo/{which}', 'photo')->whereIn('which', ['in', 'out']);

            Route::get('employees',                   'employees');
            Route::post('employees',                  'storeEmployee');
            Route::put('employees/{employee}',        'updateEmployee');
            Route::delete('employees/{employee}',     'destroyEmployee');
            Route::get('employees/{employee}/month',  'employeeMonth');
            Route::put('employees/{employee}/record', 'saveRecord');
            Route::put('tolerance',                   'updateTolerance');

            Route::get('devices',             'devices');
            Route::post('devices',            'storeDevice');
            Route::delete('devices/{device}', 'destroyDevice');
        });

        Route::get('activity-logs', [Admin\ActivityLogController::class, 'index']);

        Route::get('backups',                [Admin\BackupController::class, 'index']);
        Route::post('backups',               [Admin\BackupController::class, 'store'])->middleware('throttle:5,1');
        Route::put('backups/settings',       [Admin\BackupController::class, 'settings']);
        Route::get('backups/{name}/download', [Admin\BackupController::class, 'download'])->where('name', '[A-Za-z0-9_.\-]+');

        Route::get('mail-settings',       [Admin\MailSettingController::class, 'index']);
        Route::put('mail-settings',       [Admin\MailSettingController::class, 'update']);
        Route::post('mail-settings/test', [Admin\MailSettingController::class, 'test'])->middleware('throttle:6,1');

        Route::get('review',       [Admin\ReviewController::class, 'index']);
        Route::put('review',       [Admin\ReviewController::class, 'update']);
        Route::post('review/test', [Admin\ReviewController::class, 'test'])->middleware('throttle:6,1');

        // Controller type-hints `User $user`, so bind {user} — with the default {account} it got an empty model
        Route::patch('accounts/{user}/reset-two-factor', [Admin\AccountController::class, 'resetTwoFactor']);
        Route::apiResource('accounts', Admin\AccountController::class)->except(['show'])->parameters(['accounts' => 'user']);
    });

// ── Webhooks ──────────────────────────────────────────────────────────
Route::post('webhooks/payment/midtrans', [PaymentWebhookController::class, 'midtrans']);
Route::post('webhooks/payment/xendit',   [PaymentWebhookController::class, 'xendit']);
