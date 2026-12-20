<?php

namespace App\Models;

use App\Notifications\{BookingConfirmed, NewBookingAlert};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\{DB, Notification};

class Booking extends Model
{
    /**
     * Every order ID sent to the payment gateway starts with this. The Midtrans account is shared
     * with the café photobox, so the prefix is how this app's transactions are told apart there.
     * (Older bookings keep their ORD- IDs; lookups match the full ID, so they still work.)
     */
    public const ORDER_PREFIX = 'SELFSTUDIO-';

    protected $fillable = [
        'user_id', 'studio_id', 'slot_id', 'sessions', 'promo_code_id', 'discount_amount', 'addons_amount', 'reschedule_count', 'order_id', 'status',
        'customer_name', 'customer_email', 'customer_phone',
        'notes', 'expires_at', 'confirmed_at', 'checked_in_at', 'checked_in_by', 'reminded_at', 'review_asked_at', 'cancelled_at', 'cancelled_by',
    ];

    /** Max consecutive 30-minute sessions in one booking (4 = 2 hours). */
    public const MAX_SESSIONS = 4;

    /** Max photobox sessions in one booking (also capped by the studio's hourly quota). */
    public const MAX_PHOTOBOX_SESSIONS = 10;

    protected $appends = ['end_time'];

    protected function casts(): array
    {
        return [
            'sessions'        => 'integer',
            'discount_amount' => 'integer',
            'addons_amount'   => 'integer',
            'expires_at'      => 'datetime',
            'confirmed_at'    => 'datetime',
            'checked_in_at'   => 'datetime',
            'reminded_at'     => 'datetime',
            'review_asked_at' => 'datetime',
            'cancelled_at'    => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function studio()
    {
        return $this->belongsTo(Studio::class);
    }

    /** First slot of the booking (date + start time). */
    public function slot()
    {
        return $this->belongsTo(Slot::class);
    }

    /** Every slot this booking holds — consecutive, same studio and day. */
    public function slots()
    {
        return $this->belongsToMany(Slot::class, 'booking_slot')->orderBy('start_time');
    }

    /** End of the last session, "HH:MM" — slots are consecutive, so first start + n × 30 min. Null for a photobox (only an arrival time). */
    public function getEndTimeAttribute(): ?string
    {
        if (! $this->slot || $this->isPhotobox()) return null;

        return \Carbon\Carbon::parse($this->slot->start_time)
            ->addMinutes(\App\Services\SlotGenerator::SLOT_MINUTES * max(1, (int) $this->sessions))
            ->format('H:i');
    }

    public function isPhotobox(): bool
    {
        return (bool) $this->studio?->isPhotobox();
    }

    /** "14:00 – 15:00", or just the arrival time "14:00" for a photobox. */
    public function timeRange(): string
    {
        $start = substr($this->slot->start_time, 0, 5);

        return $this->isPhotobox() ? $start : $start . ' – ' . $this->end_time;
    }

    /** "60 menit" for a studio, "2 sesi photobox" for a photobox. */
    public function lengthLabel(): string
    {
        return $this->isPhotobox() ? "{$this->sessions} sesi photobox" : ($this->sessions * \App\Services\SlotGenerator::SLOT_MINUTES) . ' menit';
    }

    /** When the booking is over: end of the sessions, or end of the arrival hour for a photobox. */
    public function endsAt(): \Carbon\Carbon
    {
        return $this->isPhotobox()
            ? \Carbon\Carbon::parse($this->slot->date . ' ' . $this->slot->end_time)
            : $this->startsAt()->addMinutes(\App\Services\SlotGenerator::SLOT_MINUTES * max(1, (int) $this->sessions));
    }

    private function slotIds(): array
    {
        $ids = DB::table('booking_slot')->where('booking_id', $this->id)->pluck('slot_id')->all();

        return $ids ?: array_filter([$this->slot_id]);
    }

    /** Mark every held slot as booked (payment done). */
    public function bookSlots(): void
    {
        if ($this->isPhotobox()) {
            \App\Services\SlotBooker::syncQuota($this->slotIds()); // shared hour: full only when the quota is used up
            return;
        }
        Slot::whereIn('id', $this->slotIds())->update(['status' => 'booked', 'locked_until' => null]);
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    public function promoCode()
    {
        return $this->belongsTo(PromoCode::class);
    }

    public function addons()
    {
        return $this->hasMany(BookingAddon::class);
    }

    /** Studio price before the promo (what the sessions cost, add-ons excluded). */
    public function sessionsPrice(): int
    {
        return (int) $this->payment?->amount + (int) $this->discount_amount - (int) $this->addons_amount;
    }

    /** Session start as a moment in time. */
    public function startsAt(): \Carbon\Carbon
    {
        return \Carbon\Carbon::parse($this->slot->date . ' ' . $this->slot->start_time);
    }

    /** Nothing left to pay (100% promo): confirm without a payment gateway. */
    public function confirmFree(): void
    {
        DB::transaction(function () {
            $this->update(['status' => 'confirmed', 'confirmed_at' => now()]);
            $this->bookSlots();
            $this->payment()->update(['gateway' => 'cash', 'method' => 'promo', 'status' => 'paid', 'paid_at' => now()]);
            $this->sendConfirmation();
        });
    }

    /** The payment gateway couldn't start a transaction — undo the booking so the slot frees up at once. */
    public function cancelUnpaid(): void
    {
        DB::transaction(function () {
            $this->update(['status' => 'cancelled']);
            $this->payment()->update(['status' => 'failed']);
            $this->releaseSlots();
        });
    }

    /**
     * Expire pending bookings past their payment window. The ExpireBooking job does
     * this too, but only when a queue worker runs — this is the safety net, called
     * whenever slots or booking status are read (and every minute by the scheduler).
     */
    public static function expireStale(): void
    {
        static::where('status', 'onsite')->where('expires_at', '<', now())->update(['status' => 'expired']);

        static::where('status', 'pending')->where('expires_at', '<', now())->pluck('id')
            ->each(fn ($id) => DB::transaction(function () use ($id) {
                $booking = static::whereKey($id)->where('status', 'pending')->lockForUpdate()->first();
                if (! $booking) return;

                $booking->update(['status' => 'expired']);
                $booking->releaseSlots();
            }));
    }

    /**
     * Email the confirmation to the address entered at checkout (most customers are guests),
     * and tell the studio a booking came in.
     *
     * @param  string  $kind  confirmed | rescheduled | onsite
     * @param  bool  $notifyStudio  false when an admin did it themselves (e.g. took cash at the desk)
     */
    public function sendConfirmation(string $kind = 'confirmed', bool $notifyStudio = true): void
    {
        // Paid / confirmed: hand out the customer's referral code and reward whoever referred them
        if ($kind === 'confirmed') \App\Services\Referral::onConfirmed($this);

        Notification::route('mail', $this->customer_email)->notify(new BookingConfirmed($this, $kind));

        if ($notifyStudio && $to = self::studioRecipients()) {
            Notification::route('mail', $to)->notify(new NewBookingAlert($this, $kind));
        }
    }

    /** Addresses for new-booking alerts: the one(s) set in admin → Email, else every admin account. */
    public static function studioRecipients(): array
    {
        $set = array_values(array_filter(array_map('trim', explode(',', (string) Setting::get('admin_notify_email')))));

        return $set ?: User::where('role', 'admin')->pluck('email')->all();
    }

    /** Why this booking can't be checked in right now, or null when it can. */
    public function checkInBlockedReason(): ?string
    {
        return match (true) {
            $this->checked_in_at !== null => 'Booking ini SUDAH DIPAKAI: check-in ' . $this->checked_in_at->format('d/m/Y H:i') . ($this->checked_in_by ? " oleh {$this->checked_in_by}" : '') . '.',
            $this->status === 'onsite'    => 'Customer belum bayar. Klik "Sudah Bayar" dulu, lalu check-in.',
            $this->status !== 'confirmed' => 'Hanya booking yang sudah lunas yang bisa di-check-in.',
            ! $this->slot                 => 'Booking ini tidak punya jadwal.',
            $this->slot->date !== today()->toDateString() => 'Check-in hanya bisa di hari sesi (' . \Carbon\Carbon::parse($this->slot->date)->locale('id')->translatedFormat('d F Y') . ').',
            now()->lt($this->checkInOpensAt()) => 'Check-in baru dibuka jam ' . $this->checkInOpensAt()->format('H:i') . ' (' . self::CHECK_IN_EARLY_MINUTES . ' menit sebelum sesi).',
            default                       => null,
        };
    }

    /** How early before the session a customer can be checked in (late arrivals: until the day ends). */
    public const CHECK_IN_EARLY_MINUTES = 30;

    public function checkInOpensAt(): \Carbon\Carbon
    {
        return $this->startsAt()->subMinutes(self::CHECK_IN_EARLY_MINUTES);
    }

    public const RESCHEDULE_MIN_HOURS = 24;
    public const RESCHEDULE_MAX       = 1;

    /** Why this booking can't be moved right now, or null when it can. */
    public function rescheduleBlockedReason(): ?string
    {
        $start = $this->startsAt();

        return match (true) {
            $this->status !== 'confirmed'                  => 'Hanya booking yang sudah dikonfirmasi yang bisa diubah jadwalnya.',
            $this->checked_in_at !== null                  => 'Booking ini sudah dipakai (check-in di studio).',
            $this->reschedule_count >= self::RESCHEDULE_MAX => 'Jadwal booking ini sudah pernah diubah.',
            now()->addHours(self::RESCHEDULE_MIN_HOURS)->gte($start) => 'Ubah jadwal hanya bisa paling lambat 24 jam sebelum sesi.',
            default                                        => null,
        };
    }

    /**
     * Free this booking's slots — except any another active booking has taken since
     * (e.g. the lock lapsed and someone else booked before this one was expired).
     */
    public function releaseSlots(): void
    {
        $ids = $this->slotIds();

        // Photobox hour: recount (this booking no longer holds once its status moved on)
        if ($this->isPhotobox()) {
            \App\Services\SlotBooker::syncQuota($ids);
            return;
        }

        $takenByOthers = DB::table('booking_slot')
            ->join('bookings', 'bookings.id', '=', 'booking_slot.booking_id')
            ->whereIn('booking_slot.slot_id', $ids)
            ->where('bookings.id', '!=', $this->id)
            ->whereIn('bookings.status', ['pending', 'confirmed'])
            ->pluck('booking_slot.slot_id')
            ->all();

        Slot::whereIn('id', array_diff($ids, $takenByOthers))->update(['status' => 'available', 'locked_until' => null]);
    }
}
