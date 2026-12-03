<?php

namespace App\Services;

use App\Models\{Booking, Slot, Studio};
use App\Notifications\OnsiteReservationCancelled;
use Illuminate\Database\Eloquent\{Collection, ModelNotFoundException};
use Illuminate\Support\Facades\{DB, Notification};

/**
 * Takes a run of consecutive slots for one booking (1 session = 1 slot of 30 min).
 * Call inside a DB transaction: rows are locked FOR UPDATE.
 *
 * A photobox works differently: a booking takes one arrival hour and buys N sessions;
 * the hour is shared by several bookings up to the studio's quota. Its slot is never
 * 'locked' — it is 'booked' only once the quota is used up (see syncQuota()).
 */
class SlotBooker
{
    /** Booking statuses that count against a photobox hour's quota (pay-at-studio reservations included). */
    public const HOLDING = ['pending', 'onsite', 'confirmed'];

    /**
     * The run of `$sessions` slots starting at `$startSlotId`, checked to be free,
     * back to back and inside opening hours. Locks the rows but changes nothing.
     *
     * @return Collection<int, Slot>  the slots, in time order
     *
     * @throws ModelNotFoundException  a slot in the range is taken (→ 409)
     */
    public static function run(int $studioId, int $startSlotId, int $sessions, bool $allowStarted = false, ?int $exceptBookingId = null): Collection
    {
        $start = Slot::whereKey($startSlotId)->lockForUpdate()->firstOrFail();

        abort_if($start->studio_id !== $studioId, 422, 'Slot bukan milik studio ini.');
        abort_if(! $allowStarted && $start->hasStarted(), 422, 'Jam slot ini sudah lewat. Silakan pilih waktu lain.');

        $studio = Studio::findOrFail($studioId);
        if ($studio->isPhotobox()) {
            // One arrival hour; the sessions must fit in what's left of its quota
            $max = $studio->maxSessions($start->date);
            abort_if($sessions > $max, 422, "Maksimal {$max} sesi per booking di hari ini.");
            $left = $studio->quota($start->date) - self::usedSessions($start->id, $exceptBookingId);
            if ($start->status === 'blocked' || $left < $sessions) {
                throw (new ModelNotFoundException)->setModel(Slot::class);
            }

            return new Collection([$start]);
        }
        abort_if($sessions > Booking::MAX_SESSIONS, 422, 'Durasi maksimal ' . (Booking::MAX_SESSIONS / 2) . ' jam per booking.');

        $slots = Slot::where('studio_id', $studioId)
            ->where('date', $start->date)
            ->where('start_time', '>=', $start->start_time)
            ->orderBy('start_time')
            ->limit($sessions)
            ->lockForUpdate()
            ->get();

        // Must be back-to-back: each slot starts when the previous one ends
        $consecutive = $slots->count() === $sessions
            && $slots->every(fn (Slot $s, int $i) => $i === 0 || $s->start_time === $slots[$i - 1]->end_time);
        abort_unless($consecutive, 422, 'Durasi ini melewati jam tutup studio. Pilih jam mulai yang lebih awal atau durasi lebih pendek.');

        if ($slots->contains(fn (Slot $s) => $s->status !== 'available')) {
            throw (new ModelNotFoundException)->setModel(Slot::class);
        }

        return $slots;
    }

    /**
     * Take the run: mark it 'locked' (awaiting payment) or 'booked' (paid).
     * Pending bookings whose lock lapsed and pay-at-studio reservations on these
     * slots lose them — the reservation holders are emailed.
     *
     * @param  int|null  $exceptBookingId  a booking taking its own reserved slots (onsite → paid)
     */
    public static function take(int $studioId, int $startSlotId, int $sessions, string $status, ?int $lockMinutes = null, bool $allowStarted = false, ?int $exceptBookingId = null): Collection
    {
        $slots = self::run($studioId, $startSlotId, $sessions, $allowStarted, $exceptBookingId);
        $ids   = $slots->pluck('id')->all();

        // Photobox: nothing to lock or bump — the hour just fills up (full → 'booked')
        if (Studio::find($studioId)?->isPhotobox()) {
            $slot = $slots->first();
            $full = self::usedSessions($slot->id, $exceptBookingId) + $sessions >= $slot->studio->quota($slot->date);
            $slot->update(['status' => $full ? 'booked' : 'available', 'locked_until' => null]);

            return $slots;
        }

        Slot::whereIn('id', $ids)->update([
            'status'       => $status,
            'locked_until' => $lockMinutes ? now()->addMinutes($lockMinutes) : null,
        ]);

        $holding = fn () => Booking::where(fn ($q) => $q->whereIn('slot_id', $ids)
                ->orWhereIn('id', DB::table('booking_slot')->whereIn('slot_id', $ids)->select('booking_id')))
            ->when($exceptBookingId, fn ($q) => $q->whereKeyNot($exceptBookingId));

        // A pending booking still holding one of these slots let its lock lapse — retire it
        $holding()->where('status', 'pending')->update(['status' => 'expired']);

        // Pay-at-studio reservations never held the slot: whoever pays first gets it
        $holding()->where('status', 'onsite')->get()->each(function (Booking $b) {
            $b->update(['status' => 'cancelled']);
            Notification::route('mail', $b->customer_email)->notify(new OnsiteReservationCancelled($b));
        });

        return $slots;
    }

    /** Active pay-at-studio reservation on any of these slots (only one is allowed per slot). */
    public static function hasOnsiteReservation(Collection $slots, ?int $exceptBookingId = null): bool
    {
        return Booking::where('status', 'onsite')
            ->whereIn('id', DB::table('booking_slot')->whereIn('slot_id', $slots->pluck('id'))->select('booking_id'))
            ->when($exceptBookingId, fn ($q) => $q->whereKeyNot($exceptBookingId))
            ->exists();
    }

    /** Record which slots a booking holds (first one also goes in bookings.slot_id). */
    public static function attach(Booking $booking, Collection $slots): void
    {
        $old = DB::table('booking_slot')->where('booking_id', $booking->id)->pluck('slot_id')->all();
        DB::table('booking_slot')->where('booking_id', $booking->id)->delete();
        DB::table('booking_slot')->insert($slots->map(fn (Slot $s) => ['booking_id' => $booking->id, 'slot_id' => $s->id])->all());

        // Photobox: the hours' fill level changed (e.g. moved from one hour to another)
        self::syncQuota([...$old, ...$slots->pluck('id')->all()]);
    }

    /** Photobox sessions already taken in this hour by active bookings. */
    public static function usedSessions(int $slotId, ?int $exceptBookingId = null): int
    {
        return (int) DB::table('booking_slot')
            ->join('bookings', 'bookings.id', '=', 'booking_slot.booking_id')
            ->where('booking_slot.slot_id', $slotId)
            ->whereIn('bookings.status', self::HOLDING)
            ->when($exceptBookingId, fn ($q) => $q->where('bookings.id', '!=', $exceptBookingId))
            ->sum('bookings.sessions');
    }

    /**
     * Sessions taken per photobox hour, for listing many slots at once.
     *
     * @param  array<int>  $slotIds
     * @return array<int, int>  slot id => sessions taken
     */
    public static function usedBySlot(array $slotIds): array
    {
        if (! $slotIds) return [];

        return DB::table('booking_slot')
            ->join('bookings', 'bookings.id', '=', 'booking_slot.booking_id')
            ->whereIn('booking_slot.slot_id', $slotIds)
            ->whereIn('bookings.status', self::HOLDING)
            ->groupBy('booking_slot.slot_id')
            ->selectRaw('booking_slot.slot_id, SUM(bookings.sessions) as used')
            ->pluck('used', 'slot_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * Re-derive photobox hours' status from their bookings: 'booked' when the quota is used up,
     * else 'available'. Blocked hours stay blocked; studio (non-photobox) slots are left alone.
     *
     * @param  array<int>  $slotIds
     */
    public static function syncQuota(array $slotIds): void
    {
        $slots = Slot::with('studio')->whereIn('id', array_unique($slotIds))->where('status', '!=', 'blocked')->get()
            ->filter(fn (Slot $s) => $s->studio?->isPhotobox());
        if ($slots->isEmpty()) return;

        $used = self::usedBySlot($slots->pluck('id')->all());
        foreach ($slots as $s) {
            $status = ($used[$s->id] ?? 0) >= $s->studio->quota($s->date) ? 'booked' : 'available';
            if ($s->status !== $status || $s->locked_until) $s->update(['status' => $status, 'locked_until' => null]);
        }
    }
}
