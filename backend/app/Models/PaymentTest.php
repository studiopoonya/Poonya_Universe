<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentTest extends Model
{
    // Same SELFSTUDIO- prefix as bookings, so the shared Midtrans account tells them apart
    public const PREFIX = Booking::ORDER_PREFIX . 'TEST-';

    /** Before the SELFSTUDIO- prefix; charges started then may still get a webhook */
    private const LEGACY_PREFIX = 'TEST-';

    public static function isTestOrder(string $orderId): bool
    {
        return str_starts_with($orderId, self::PREFIX) || str_starts_with($orderId, self::LEGACY_PREFIX);
    }

    protected $fillable = ['order_id', 'provider', 'amount', 'status', 'method', 'gateway_payload', 'paid_at', 'created_by'];

    protected function casts(): array
    {
        return [
            'amount'          => 'integer',
            'gateway_payload' => 'array',
            'paid_at'         => 'datetime',
        ];
    }

    /** Apply a gateway outcome (paid | failed | pending); a paid test never goes back. */
    public function record(string $outcome, ?string $method, array $payload): void
    {
        if ($this->status === 'paid' || $outcome === 'pending') {
            $this->update(['method' => $method ?: $this->method, 'gateway_payload' => $payload]);
            return;
        }

        $this->update([
            'status'          => $outcome,
            'method'          => $method ?: $this->method,
            'gateway_payload' => $payload,
            'paid_at'         => $outcome === 'paid' ? now() : null,
        ]);
    }
}
