<?php

namespace App\Models;

use App\Services\{Activity, PaymentGatewayService, Receipt};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** A QRIS payment made by the team for anything that isn't a booking; `note` says what it was for. */
class ManualCharge extends Model
{
    // Same SELFSTUDIO- prefix as bookings, so the shared Midtrans account tells them apart
    public const PREFIX = Booking::ORDER_PREFIX . 'MANUAL-';

    /** QRIS allows at most Rp 10 million per payment. */
    public const MAX_AMOUNT = 10_000_000;

    protected $fillable = [
        'order_id', 'note', 'provider', 'gateway_ref', 'amount', 'status', 'method',
        'qr_string', 'payment_token', 'payment_url', 'gateway_payload', 'expires_at', 'paid_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount'          => 'integer',
            'gateway_payload' => 'array',
            'expires_at'      => 'datetime',
            'paid_at'         => 'datetime',
        ];
    }

    public static function isManualOrder(string $orderId): bool
    {
        return str_starts_with($orderId, self::PREFIX);
    }

    /**
     * Apply a gateway outcome (paid | failed | pending). The webhook and the status check can arrive
     * together, so the row is locked: a payment is logged once and a paid charge never goes back.
     * Money arriving after "failed" still counts as paid.
     */
    public static function record(string $orderId, string $outcome, ?string $method, ?string $ref, array $payload): void
    {
        DB::transaction(function () use ($orderId, $outcome, $method, $ref, $payload) {
            $charge = self::where('order_id', $orderId)->lockForUpdate()->first();
            if (! $charge || $charge->status === 'paid' || $outcome === 'pending') return;

            $charge->update([
                'status'          => $outcome,
                'method'          => $method ?: $charge->method,
                'gateway_ref'     => $ref ?: $charge->gateway_ref,
                'gateway_payload' => $payload,
                'paid_at'         => $outcome === 'paid' ? now() : null,
            ]);

            if ($outcome === 'paid') {
                Activity::log('payment.manual_paid', "QRIS manual \"{$charge->note}\" lunas — " . Receipt::rupiah($charge->amount), $charge, ['amount' => $charge->amount], actor: 'Midtrans/Xendit');
            }
        });
    }

    /** Ask the gateway how this charge stands (works without webhooks). */
    public function refreshFromGateway(PaymentGatewayService $gateway): void
    {
        if ($this->status !== 'pending') return;

        $s = $gateway->fetchStatus($this->provider, $this->order_id);
        self::record($this->order_id, $s['outcome'], $s['method'], $s['payload']['transaction_id'] ?? $s['payload']['id'] ?? null, $s['payload']);
        $this->refresh();
    }

    /**
     * Close codes nobody paid. The gateway is asked first, so a payment whose webhook got lost is
     * still counted; one it knows nothing about an hour after expiring is closed here.
     */
    public static function closeExpired(PaymentGatewayService $gateway): void
    {
        self::where('status', 'pending')->where('expires_at', '<', now()->subMinute())->oldest('id')->limit(20)->get()
            ->each(function (self $charge) use ($gateway) {
                try {
                    $charge->refreshFromGateway($gateway);
                } catch (\Throwable) {
                    return; // gateway unreachable: try again on the next run
                }
                if ($charge->status === 'pending' && $charge->expires_at->lt(now()->subHour())) {
                    self::record($charge->order_id, 'failed', null, null, []);
                }
            });
    }
}
