<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Booking, Slot};
use App\Services\{Activity, CancellationPolicy, Pricing, Receipt, Referral, SlotBooker};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\DB;

/**
 * Customer self-service ("Cek Booking"): look up a booking with Order ID + email,
 * move it to another slot once (up to 24 hours before the session), or cancel it
 * under the refund policy.
 */
class ManageBookingController extends Controller
{
    public function lookup(Request $request): JsonResponse
    {
        $booking = $this->find($request);

        return response()->json($this->present($booking));
    }

    public function reschedule(Request $request): JsonResponse
    {
        $request->validate(['slot_id' => ['required', 'integer', 'exists:slots,id']]);
        $booking = $this->find($request);

        $booking = DB::transaction(function () use ($booking, $request) {
            $booking = Booking::with('slot', 'studio', 'payment')->lockForUpdate()->findOrFail($booking->id);
            abort_if($reason = $booking->rescheduleBlockedReason(), 422, (string) $reason);

            $new = Slot::findOrFail($request->slot_id);
            abort_if($new->id === $booking->slot_id, 422, 'Itu jadwal kamu yang sekarang.');
            abort_if($new->studio_id !== $booking->studio_id, 422, 'Ubah jadwal hanya bisa di studio yang sama.');

            // Session price must match (e.g. weekday → weekend costs more); the admin handles those by hand.
            // Add-ons don't depend on the day, so they're left out of the comparison.
            abort_if(
                Pricing::quote($booking->studio, $new, null, $booking->sessions)['base_price'] !== $booking->sessionsPrice(),
                422,
                'Harga di jadwal itu berbeda (weekday/weekend). Pilih jadwal dengan harga yang sama atau hubungi admin.'
            );

            // Free the old run first so the new one may overlap it (e.g. shift by 30 min);
            // if the new run can't be taken, the transaction rolls this back
            $booking->releaseSlots();
            try {
                $slots = SlotBooker::take($booking->studio_id, $new->id, $booking->sessions, 'booked');
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                abort(409, 'Slot ini sudah tidak tersedia. Pilih waktu lain.');
            }

            SlotBooker::attach($booking, $slots);
            $booking->update(['slot_id' => $new->id, 'reschedule_count' => $booking->reschedule_count + 1, 'reminded_at' => null]);

            $booking->sendConfirmation('rescheduled');
            Activity::log('booking.rescheduled', "{$booking->customer_name} mengubah jadwal {$booking->order_id} ke {$new->date} " . substr($new->start_time, 0, 5), $booking,
                actor: $booking->customer_name . ' (customer)');

            return $booking->fresh(['slot', 'studio', 'payment']);
        });

        return response()->json([...$this->present($booking), 'message' => 'Jadwal berhasil diubah. Detail baru sudah dikirim ke email kamu.']);
    }

    /** Cancel under the refund policy; the preview shown on Cek Booking says how much comes back. */
    public function cancel(Request $request): JsonResponse
    {
        $booking = $this->find($request);
        $refund  = CancellationPolicy::cancel($booking, 'customer');

        return response()->json([
            ...$this->present($booking->fresh(['slot', 'studio', 'payment', 'addons'])),
            'message' => $refund > 0
                ? 'Booking dibatalkan. Refund ' . Receipt::rupiah($refund) . ' akan diproses admin, detailnya sudah dikirim ke email kamu.'
                : 'Booking dibatalkan.',
        ]);
    }

    /** PDF receipt — only once the booking is paid. */
    public function receipt(Request $request): \Illuminate\Http\Response
    {
        $booking = $this->find($request);
        abort_unless(Receipt::available($booking), 422, 'Invoice tersedia setelah pembayaran lunas.');

        return response(Receipt::render($booking), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . Receipt::filename($booking) . '"',
        ]);
    }

    /** Order ID + the email used at checkout — both must match. */
    private function find(Request $request): Booking
    {
        $data = $request->validate([
            'order_id' => ['required', 'string', 'max:64'],
            'email'    => ['required', 'email'],
        ]);

        $booking = Booking::with(['slot', 'studio', 'payment', 'addons'])
            ->where('order_id', strtoupper(trim($data['order_id'])))
            ->whereRaw('LOWER(customer_email) = ?', [strtolower(trim($data['email']))])
            ->first();

        abort_unless($booking, 404, 'Booking tidak ditemukan. Periksa Order ID dan email yang dipakai saat booking.');

        return $booking;
    }

    private function present(Booking $b): array
    {
        return [
            'order_id'         => $b->order_id,
            'status'           => $b->status,
            'customer_name'    => $b->customer_name,
            'studio_id'        => $b->studio_id,
            'studio'           => $b->studio?->name,
            'date'             => $b->slot?->date,
            'start_time'       => $b->slot ? substr($b->slot->start_time, 0, 5) : null,
            'end_time'         => $b->end_time,
            'sessions'         => $b->sessions,
            'photobox'         => $b->isPhotobox(),
            'checked_in_at'    => $b->checked_in_at?->toIso8601String(),
            'amount'           => $b->payment?->amount,
            'payment_status'   => $b->payment?->status,
            'refund_amount'    => $b->payment?->refund_amount,
            'addons'           => $b->addons->map(fn ($a) => ['name' => $a->name, 'qty' => $a->qty, 'total' => $a->total()])->values(),
            'rescheduled'      => $b->reschedule_count > 0,
            'reschedule_error' => $b->slot ? $b->rescheduleBlockedReason() : 'Booking ini tidak punya jadwal.',
            'cancel'           => CancellationPolicy::preview($b),
            'cancellation_policy' => CancellationPolicy::summary(),
            'referral_code'    => $b->status === 'confirmed' ? Referral::codeFor($b->customer_email)?->code : null,
        ];
    }
}
