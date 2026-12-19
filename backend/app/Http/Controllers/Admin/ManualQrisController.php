<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ManualCharge;
use App\Services\{Activity, PaymentGatewayService, Receipt};
use Carbon\Carbon;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Str;

/** "QRIS Manual": codes the team makes for things outside a booking. Shown to customers, so it never lists other payments. */
class ManualQrisController extends Controller
{
    public function __construct(private PaymentGatewayService $gateway) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:' . ManualCharge::MAX_AMOUNT],
            'note'   => ['required', 'string', 'max:150'],
        ], [
            'amount.*'      => 'Nominal harus antara Rp 1 dan ' . Receipt::rupiah(ManualCharge::MAX_AMOUNT) . '.',
            'note.required' => 'Isi dulu keterangannya: pembayaran ini untuk apa.',
            'note.max'      => 'Keterangan maksimal 150 huruf.',
        ]);

        $user    = $request->user();
        $orderId = ManualCharge::PREFIX . strtoupper(Str::random(8)) . '-' . time();

        // Saved before calling the gateway, so a payment can never arrive for an unknown order
        $charge = ManualCharge::create([
            'order_id'   => $orderId,
            'note'       => $data['note'],
            'amount'     => $data['amount'],
            'provider'   => PaymentGatewayService::provider(),
            'expires_at' => now()->addMinutes(PaymentGatewayService::PAY_WITHIN_MINUTES),
            'created_by' => $user->id,
        ]);

        try {
            $payment = $this->gateway->charge(
                orderId:     $orderId,
                amount:      $charge->amount,
                name:        $user->name,
                email:       $user->email,
                phone:       null,
                description: $charge->note,
                finishUrl:   config('app.frontend_url') . '/admin/qris',
            );
        } catch (\Throwable $e) {
            $charge->delete(); // no code was ever shown, so nobody can pay it

            return response()->json([
                'message' => 'Gateway menolak: ' . Str::limit(preg_replace('/^\w+ error: /', '', $e->getMessage()), 300),
            ], 502);
        }

        $charge->update(array_filter([
            'qr_string'     => $payment['qr_string'] ?? null,
            'payment_token' => $payment['payment_token'] ?? null,
            'payment_url'   => $payment['payment_url'] ?? null,
            'expires_at'    => isset($payment['expires_at']) ? Carbon::parse($payment['expires_at'])->setTimezone(config('app.timezone')) : null,
        ]));
        Activity::log('payment.manual_created', "QRIS manual dibuat: \"{$charge->note}\" — " . Receipt::rupiah($charge->amount), $charge);

        return response()->json($this->present($charge->fresh()), 201);
    }

    /** The code this account made last, if it can still be paid (to reopen it after a refresh). */
    public function latest(Request $request): JsonResponse
    {
        $orderId = ManualCharge::where('created_by', $request->user()->id)
            ->where('status', 'pending')->where('expires_at', '>', now())
            ->latest('id')->value('order_id');

        return response()->json(['order_id' => $orderId]);
    }

    /** One manual QRIS with its code; asks the gateway directly while still unpaid (no webhook needed). */
    public function show(string $orderId): JsonResponse
    {
        $charge = ManualCharge::where('order_id', $orderId)->firstOrFail();

        try {
            $charge->refreshFromGateway($this->gateway);
        } catch (\Throwable $e) {
            report($e); // keep showing "pending"; the next poll retries
        }

        return response()->json($this->present($charge));
    }

    private function present(ManualCharge $c): array
    {
        return [
            ...$c->only(['order_id', 'note', 'provider', 'amount', 'status', 'method', 'qr_string', 'payment_token', 'payment_url']),
            'expires_at' => $c->expires_at?->toIso8601String(),
            'paid_at'    => $c->paid_at?->toIso8601String(),
        ];
    }
}
