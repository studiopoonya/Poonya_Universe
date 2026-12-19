<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Booking, Payment, Slot, Studio};
use App\Services\{Activity, CancellationPolicy, Receipt, SlotBooker};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Support\Csv;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BookingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Booking::expireStale();

        // ?per_page=10|20|50 from the list; anything else falls back to 20
        $perPage = in_array((int) $request->per_page, [10, 20, 50], true) ? (int) $request->per_page : 20;

        return response()->json($this->sorted($this->filtered($request), $request->sort)->paginate($perPage));
    }

    /** Same filters as the list, as a CSV that opens directly in Excel (Indonesian locale). */
    public function export(Request $request): StreamedResponse
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        $query = $this->filtered($request)
            ->when($request->month, fn ($q) => $q->whereHas('slot', fn ($s) => $s->where('date', 'like', "{$request->month}-%")))
            ->with(['promoCode', 'addons']);
        $query = $this->sorted($query, $request->sort);

        $name = 'booking-' . ($request->month ?: now()->format('Y-m-d')) . '.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows names correctly
            fputcsv($out, ['Order ID', 'Tanggal Sesi', 'Jam', 'Sesi', 'Studio', 'Nama', 'Email', 'No. HP', 'Status Booking', 'Check-in',
                'Kode Promo', 'Diskon', 'Add-on', 'Total Add-on', 'Total Bayar', 'Status Bayar', 'Refund', 'Metode', 'Dibuat'], ';');

            $query->chunk(500, function ($bookings) use ($out) {
                foreach ($bookings as $b) {
                    fputcsv($out, [
                        $b->order_id,
                        $b->slot?->date,
                        $b->slot ? substr($b->slot->start_time, 0, 5) . '-' . $b->end_time : '',
                        $b->sessions,
                        Csv::text($b->studio?->name),
                        Csv::text($b->customer_name),
                        Csv::text($b->customer_email),
                        // ="..." keeps Excel from dropping the leading 0 / using scientific notation
                        '="' . $b->customer_phone . '"',
                        $b->status,
                        $b->checked_in_at?->format('Y-m-d H:i'),
                        $b->promoCode?->code,
                        $b->discount_amount,
                        Csv::text($b->addons->map(fn ($a) => $a->qty > 1 ? "{$a->name} x{$a->qty}" : $a->name)->implode(', ')),
                        $b->addons_amount,
                        $b->payment?->amount,
                        $b->payment?->status,
                        $b->payment?->refund_amount,
                        $b->payment?->method,
                        $b->created_at?->format('Y-m-d H:i'),
                    ], ';');
                }
            });

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * latest (default) / oldest = when the booking was made;
     * session_desc / session_asc = by the session's date and time.
     */
    private function sorted($query, ?string $sort)
    {
        $slot = fn (string $col) => \App\Models\Slot::select($col)->whereColumn('slots.id', 'bookings.slot_id');

        return match ($sort) {
            'oldest'       => $query->orderBy('bookings.id'),
            'session_desc' => $query->orderByDesc($slot('date'))->orderByDesc($slot('start_time'))->orderByDesc('bookings.id'),
            'session_asc'  => $query->orderBy($slot('date'))->orderBy($slot('start_time'))->orderBy('bookings.id'),
            default        => $query->orderByDesc('bookings.id'),
        };
    }

    private function filtered(Request $request)
    {
        return Booking::with(['studio', 'slot', 'payment', 'user', 'addons'])
            ->when($request->search, fn ($q) => $q->where(function ($q) use ($request) {
                $q->where('customer_name',  'like', "%{$request->search}%")
                  ->orWhere('customer_phone', 'like', "%{$request->search}%")
                  ->orWhere('order_id',      'like', "%{$request->search}%");
            }))
            ->when($request->status === 'refund', fn ($q) => $q->whereHas('payment', fn ($p) => $p->where('status', 'refund_pending')))
            ->when($request->status === 'used', fn ($q) => $q->whereNotNull('checked_in_at'))
            ->when($request->status && ! in_array($request->status, ['refund', 'used'], true), fn ($q) => $q->where('status', $request->status))
            ->when($request->date,   fn ($q) => $q->whereHas('slot', fn ($s) => $s->where('date', $request->date)));
    }

    public function show(Booking $booking): JsonResponse
    {
        return response()->json([
            ...$booking->load(['studio', 'slot', 'payment', 'user', 'addons', 'promoCode'])->toArray(),
            'cancel_preview' => CancellationPolicy::preview($booking, byAdmin: true),
        ]);
    }

    /**
     * Cancel from the admin side. A paid booking is flagged for a full refund unless the
     * admin enters a smaller amount (e.g. the customer asked late and the policy applies).
     */
    public function cancel(Request $request, Booking $booking): JsonResponse
    {
        $data = $request->validate(['refund_amount' => ['nullable', 'integer', 'min:0']]);
        abort_if(! in_array($booking->status, ['pending', 'onsite', 'confirmed']), 422, 'Booking ini tidak bisa dibatalkan.');

        $refund = CancellationPolicy::cancel($booking, 'admin', $data['refund_amount'] ?? null);

        return response()->json([
            'message' => $refund > 0 ? 'Booking dibatalkan. Refund ' . Receipt::rupiah($refund) . ' ditandai perlu diproses.' : 'Booking dibatalkan.',
        ]);
    }

    /** Admin returned the money for a refund-pending payment. */
    public function markRefunded(Booking $booking): JsonResponse
    {
        abort_unless($booking->payment?->status === 'refund_pending', 422, 'Booking ini tidak sedang menunggu refund.');

        $booking->payment()->update(['status' => 'refunded', 'refunded_at' => now()]);
        Activity::log('payment.refunded', "Refund " . Receipt::rupiah($booking->payment->refund_amount ?? $booking->payment->amount) . " untuk {$booking->order_id} ({$booking->customer_name}) sudah dikembalikan", $booking);

        return response()->json(['message' => 'Refund dicatat.']);
    }

    /** Manually confirm a pending booking (e.g. after receiving cash). */
    /**
     * Manually confirm a booking: a pending one (e.g. paid outside Midtrans), or a
     * pay-at-studio reservation when the customer arrives and pays cash.
     */
    public function confirm(Request $request, Booking $booking): JsonResponse
    {
        abort_if(! in_array($booking->status, ['pending', 'onsite']), 422, 'Hanya booking menunggu / bayar di tempat yang bisa dikonfirmasi.');

        // Cash at the counter: record what was handed over so the change is on file
        $isCash = $booking->payment?->gateway === 'cash';
        $data = $request->validate([
            'cash_received' => [$booking->status === 'onsite' && $booking->payment?->amount > 0 ? 'required' : 'nullable', 'integer', 'min:' . (int) $booking->payment?->amount],
        ], ['cash_received.min' => 'Uang yang diterima kurang dari tagihan.', 'cash_received.required' => 'Masukkan jumlah uang yang diterima.']);
        $cash = $isCash ? ($data['cash_received'] ?? null) : null;

        try {
            DB::transaction(function () use ($booking, $cash) {
                if ($booking->status === 'onsite') {
                    // Its slots were never locked: take them now, unless someone paid online first
                    SlotBooker::take($booking->studio_id, $booking->slot_id, $booking->sessions, 'booked', allowStarted: true, exceptBookingId: $booking->id);
                } else {
                    $booking->bookSlots();
                }

                $booking->update(['status' => 'confirmed', 'confirmed_at' => now()]);
                $booking->payment()->update([
                    'status'        => 'paid',
                    'paid_at'       => now(),
                    'method'        => $booking->payment->gateway === 'cash' ? 'cash' : $booking->payment->method,
                    'cash_received' => $cash,
                    'cash_change'   => $cash !== null ? $cash - $booking->payment->amount : null,
                ]);
                $booking->sendConfirmation(notifyStudio: false); // the admin is the one confirming
            });
            Activity::log('booking.confirmed', "Booking {$booking->order_id} ({$booking->customer_name}) dikonfirmasi manual" . ($cash !== null ? ', tunai ' . Receipt::rupiah($booking->payment->amount) : ''), $booking);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json(['message' => 'Jadwal ini sudah diambil customer lain yang bayar online. Pilih jam lain untuk customer ini.'], 409);
        }

        return response()->json(['message' => 'Booking dikonfirmasi.']);
    }

    /**
     * The customer arrived: mark the booking as used, so the same booking (email / Order ID)
     * can't be used for a second session, cancelled for a refund or moved afterwards.
     * Once the session is over, staff must say when the customer came (arrived_at, "HH:MM").
     */
    public function checkIn(Request $request, Booking $booking): JsonResponse
    {
        $request->validate(['arrived_at' => 'nullable|date_format:H:i'], ['arrived_at.date_format' => 'Jam datang tidak valid.']);

        $booking = DB::transaction(function () use ($request, $booking) {
            $booking = Booking::with(['slot', 'studio'])->lockForUpdate()->findOrFail($booking->id);
            abort_if($reason = $booking->checkInBlockedReason(), 422, (string) $reason);

            $arrived = $request->filled('arrived_at') ? today()->setTimeFromTimeString($request->arrived_at) : null;
            abort_if(! $arrived && now()->gt($booking->endsAt()), 422, 'Sesi ini sudah selesai jam ' . $booking->endsAt()->format('H:i') . '. Isi dulu customer datang jam berapa.');
            abort_if($arrived?->lt($booking->checkInOpensAt()), 422, 'Jam datang paling awal ' . $booking->checkInOpensAt()->format('H:i') . ' (' . Booking::CHECK_IN_EARLY_MINUTES . ' menit sebelum sesi).');
            // A few minutes of slack: the tablet's clock may run ahead of the server's
            abort_if($arrived?->gt(now()->addMinutes(5)), 422, 'Jam datang tidak boleh lebih dari jam sekarang.');

            $booking->update(['checked_in_at' => $arrived?->min(now()) ?? now(), 'checked_in_by' => $request->user()?->name]);

            return $booking;
        });
        Activity::log('booking.checked_in', "{$booking->customer_name} check-in ({$booking->order_id}) — {$booking->studio?->name} {$booking->timeRange()}"
            . ($request->filled('arrived_at') ? ', datang jam ' . $booking->checked_in_at->format('H:i') . ' (dicatat jam ' . now()->format('H:i') . ')' : ''), $booking);

        return response()->json(['message' => "Check-in {$booking->customer_name} berhasil. Selamat berfoto! 📸", 'checked_in_at' => $booking->checked_in_at]);
    }

    /**
     * Bookings of one month for the calendar view (active and used ones; no cancelled / expired).
     */
    public function calendar(Request $request): JsonResponse
    {
        $data = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        Booking::expireStale();

        $bookings = Booking::with(['studio:id,name,color,type', 'slot:id,date,start_time,end_time'])
            ->whereIn('status', ['pending', 'onsite', 'confirmed'])
            ->whereHas('slot', fn ($q) => $q->where('date', 'like', "{$data['month']}-%"))
            ->get()
            ->map(fn (Booking $b) => [
                'id'            => $b->id,
                'order_id'      => $b->order_id,
                'date'          => $b->slot->date,
                'start_time'    => substr($b->slot->start_time, 0, 5),
                'end_time'      => $b->end_time,
                'sessions'      => $b->sessions,
                'customer_name' => $b->customer_name,
                'status'        => $b->status,
                'checked_in'    => $b->checked_in_at !== null,
                'studio'        => $b->studio?->only(['id', 'name', 'color', 'type']),
            ])
            ->sortBy(fn ($b) => $b['date'] . $b['start_time'])
            ->values();

        return response()->json($bookings);
    }

    /** PDF receipt for a paid booking (e.g. a customer asks for one at the desk). */
    public function receipt(Booking $booking): \Illuminate\Http\Response
    {
        abort_unless(\App\Services\Receipt::available($booking), 422, 'Invoice hanya untuk booking yang sudah lunas.');

        return response(\App\Services\Receipt::render($booking), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . \App\Services\Receipt::filename($booking) . '"',
        ]);
    }
}
