<?php

namespace App\Services;

use App\Models\{Booking, Setting};
use App\Notifications\{BookingCancelled, NewBookingAlert};
use Illuminate\Support\Facades\{DB, Notification};

/**
 * How much comes back when a booking is cancelled, decided by how long before the session:
 *   ≥ full_hours before     → 100% refund
 *   ≥ partial_hours before  → partial_percent refund
 *   later than that         → no refund (the slot is still freed for someone else)
 * Admins set the numbers in Settings. A pay-at-studio reservation has paid nothing, so it just ends.
 */
class CancellationPolicy
{
    /** @return array{customer_cancel:bool, full_hours:int, partial_hours:int, partial_percent:int} */
    public static function settings(): array
    {
        return [
            'customer_cancel' => Setting::get('cancel_customer_enabled', '1') === '1',
            'full_hours'      => (int) Setting::get('cancel_full_refund_hours', 48),
            'partial_hours'   => (int) Setting::get('cancel_partial_refund_hours', 24),
            'partial_percent' => (int) Setting::get('cancel_partial_refund_percent', 50),
        ];
    }

    /** One-line rules for customers (booking form, Cek Booking, invoice). */
    public static function summary(): string
    {
        $s = self::settings();
        $parts = ["Batal ≥ {$s['full_hours']} jam sebelum sesi: refund 100%"];
        if ($s['partial_percent'] > 0 && $s['partial_hours'] < $s['full_hours']) {
            $parts[] = "≥ {$s['partial_hours']} jam: refund {$s['partial_percent']}%";
        }
        $parts[] = 'lebih mepet: tidak ada refund';

        return implode(' · ', $parts) . '.';
    }

    /**
     * What cancelling right now would mean for this booking.
     *
     * @return array{allowed:bool, reason:?string, paid:int, refund_percent:int, refund_amount:int}
     */
    public static function preview(Booking $booking, bool $byAdmin = false): array
    {
        $booking->loadMissing(['slot', 'payment']);
        $s    = self::settings();
        $paid = $booking->payment?->status === 'paid' ? (int) $booking->payment->amount : 0;
        $no   = fn (string $reason) => ['allowed' => false, 'reason' => $reason, 'paid' => $paid, 'refund_percent' => 0, 'refund_amount' => 0];

        if (! in_array($booking->status, ['confirmed', 'onsite', 'pending'], true)) return $no('Booking ini sudah tidak aktif.');
        if ($booking->checked_in_at) return $no('Booking ini sudah dipakai (check-in di studio), jadi tidak bisa dibatalkan.');
        if (! $byAdmin) {
            if (! $s['customer_cancel'])        return $no('Pembatalan online tidak tersedia. Hubungi admin studio.');
            if ($booking->status === 'pending') return $no('Booking ini belum dibayar. Biarkan saja, nanti batal otomatis.');
            if (! $booking->slot || $booking->startsAt()->isPast()) return $no('Sesi sudah dimulai atau lewat, jadi tidak bisa dibatalkan.');
        }

        $hours   = $booking->slot ? now()->diffInHours($booking->startsAt(), false) : 0;
        $percent = match (true) {
            $paid === 0                   => 0,
            $byAdmin                      => 100, // studio-side cancellation: full refund unless the admin enters less
            $hours >= $s['full_hours']    => 100,
            $hours >= $s['partial_hours'] => $s['partial_percent'],
            default                       => 0,
        };

        return [
            'allowed'        => true,
            'reason'         => null,
            'paid'           => $paid,
            'refund_percent' => $percent,
            'refund_amount'  => intdiv($paid * $percent, 100),
        ];
    }

    /**
     * Cancel the booking, free its slots and track any money to give back.
     *
     * @param  string  $by  customer | admin
     * @param  int|null  $refundAmount  admin override (0 … paid); null = what the policy says
     * @return int the refund owed
     */
    public static function cancel(Booking $booking, string $by, ?int $refundAmount = null): int
    {
        return DB::transaction(function () use ($booking, $by, $refundAmount) {
            $booking = Booking::with(['slot', 'payment', 'studio'])->lockForUpdate()->findOrFail($booking->id);
            $preview = self::preview($booking, $by === 'admin');
            abort_unless($preview['allowed'], 422, (string) $preview['reason']);

            $refund = $refundAmount === null ? $preview['refund_amount'] : max(0, min($refundAmount, $preview['paid']));

            // Pay-at-studio reservations never locked their slots — except in a photobox hour, where they count against the quota
            $heldSlots = $booking->status !== 'onsite' || $booking->isPhotobox();
            $booking->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by]);
            if ($heldSlots) $booking->releaseSlots();

            // No refund: the money stays "paid" (kept per the policy); otherwise track it until it's returned
            if ($refund > 0) {
                $booking->payment()->update(['status' => 'refund_pending', 'refund_amount' => $refund]);
            } elseif ($booking->payment?->status === 'pending') {
                $booking->payment()->update(['status' => 'failed']);
            }

            // A referral reward earned by this booking dies with it (unless already spent) — otherwise
            // book with your own code from another email, collect the reward, cancel for a full refund, repeat
            \App\Models\PromoCode::where('kind', 'reward')->where('source_booking_id', $booking->id)->get()
                ->filter(fn ($reward) => $reward->usedCount() === 0)
                ->each(fn ($reward) => $reward->update(['is_active' => false]));

            Notification::route('mail', $booking->customer_email)->notify(new BookingCancelled($booking, $refund, $preview['paid']));
            if ($by === 'customer' && $to = Booking::studioRecipients()) {
                Notification::route('mail', $to)->notify(new NewBookingAlert($booking, 'cancelled', $refund));
            }

            Activity::log(
                'booking.cancelled',
                "Booking {$booking->order_id} ({$booking->customer_name}) dibatalkan oleh " . ($by === 'admin' ? 'admin' : 'customer')
                    . ($refund > 0 ? ', refund ' . Receipt::rupiah($refund) : ($preview['paid'] > 0 ? ', tanpa refund' : '')),
                $booking,
                ['refund' => $refund, 'paid' => $preview['paid']],
                actor: $by === 'customer' ? $booking->customer_name . ' (customer)' : null,
            );

            return $refund;
        });
    }
}
