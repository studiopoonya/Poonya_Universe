<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\PaymentGatewayService;
use Illuminate\Http\{JsonResponse, Request};

class SettingController extends Controller
{
    public function index(): JsonResponse
    {
        // Secret keys stay in .env; only report what kind is configured so the admin can
        // spot a missing/placeholder key (payments then fail with "Unauthorized")
        $key = (string) config('services.midtrans.server_key');

        return response()->json([
            'payment_gateway'        => PaymentGatewayService::provider(),
            'midtrans_client_key'    => \App\Services\PaymentGatewayService::midtransClientKey(),
            'midtrans_is_production' => PaymentGatewayService::midtransIsProduction() ? '1' : '0',
            'server_key_status'      => match (true) {
                $key === ''                             => 'missing',
                str_starts_with($key, 'SB-Mid-server-') => 'sandbox',
                str_starts_with($key, 'Mid-server-')    => 'production',
                default                                 => 'invalid',
            },
            'xendit_key_status'      => PaymentGatewayService::xenditKeyStatus(),
            'xendit_callback_token'  => (string) config('services.xendit.callback_token') !== '',
            'xendit_webhook_url'     => rtrim((string) config('app.url'), '/') . '/api/webhooks/payment/xendit',
            'midtrans_webhook_url'   => rtrim((string) config('app.url'), '/') . '/api/webhooks/payment/midtrans',
            'cancellation'           => \App\Services\CancellationPolicy::settings(),
            'cancellation_summary'   => \App\Services\CancellationPolicy::summary(),
            'error_alerts_enabled'   => \App\Services\ErrorMonitor::enabled(),
            'health_url'             => rtrim((string) config('app.url'), '/') . '/api/health',
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'payment_gateway'        => ['nullable', 'in:' . implode(',', PaymentGatewayService::PROVIDERS)],
            // The client key is sent to every visitor's browser — refuse anything that looks like a server key
            'midtrans_client_key'    => ['nullable', 'string', 'max:100', 'not_regex:/server/i'],
            'midtrans_is_production' => ['nullable', 'boolean'],
            // Cancellation & refund policy
            'cancel_customer_enabled'       => ['nullable', 'boolean'],
            'cancel_full_refund_hours'      => ['nullable', 'integer', 'between:0,720'],
            'cancel_partial_refund_hours'   => ['nullable', 'integer', 'between:0,720', 'lte:cancel_full_refund_hours'],
            'cancel_partial_refund_percent' => ['nullable', 'integer', 'between:0,100'],
            'error_alerts_enabled'          => ['nullable', 'boolean'],
        ], [
            'cancel_partial_refund_hours.lte' => 'Batas refund sebagian harus lebih kecil atau sama dengan batas refund penuh.',
            'midtrans_client_key.not_regex' => 'Ini Server Key (rahasia), bukan Client Key. Server Key hanya boleh diisi di file .env backend. Client Key diawali "Mid-client-" / "SB-Mid-client-".',
        ]);

        foreach ($data as $key => $value) {
            // Booleans are stored as '1' / '0' so Setting::get() comparisons stay simple
            Setting::set($key, is_bool($value) ? ($value ? '1' : '0') : $value);
        }
        if ($data) \App\Services\Activity::log('settings.updated', 'Pengaturan diubah: ' . implode(', ', array_keys($data)), properties: $data);

        return response()->json(['message' => 'Pengaturan disimpan.']);
    }
}
