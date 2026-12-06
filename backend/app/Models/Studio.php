<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Studio extends Model
{
    protected $fillable = [
        'name', 'slug', 'type', 'description', 'price', 'weekend_price', 'capacity', 'session_quota', 'weekend_session_quota',
        'features', 'thumbnail_url', 'gallery', 'color', 'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'price'         => 'integer',
            'weekend_price' => 'integer',
            'session_quota' => 'integer',
            'weekend_session_quota' => 'integer',
            'features'  => 'array',
            'gallery'   => 'array',
            'is_active' => 'boolean',
        ];
    }

    public const TYPES = ['studio', 'photobox'];

    /** Most photos per studio (the booking page slides through them). */
    public const MAX_PHOTOS = 8;

    protected $appends = ['photos'];

    /** Photo URLs in order, the cover first (older studios only have thumbnail_url). */
    public function getPhotosAttribute(): array
    {
        $gallery = array_values(array_filter((array) $this->gallery));

        return $gallery ?: array_values(array_filter([$this->thumbnail_url]));
    }

    /** Photobox: customers pick an arrival hour and buy sessions; the hour is shared up to the quota. */
    public function isPhotobox(): bool
    {
        return $this->type === 'photobox';
    }

    /** Length of one bookable slot: 30-minute sessions for a studio, arrival hours for a photobox. */
    public function slotMinutes(): int
    {
        return $this->isPhotobox() ? 60 : 30;
    }

    /** Photobox sessions sold per arrival hour on that day (Sat/Sun may have their own quota). */
    public function quota(?string $date = null): int
    {
        $weekend = $date && \Carbon\Carbon::parse($date)->isWeekend() && $this->weekend_session_quota;

        return max(1, (int) ($weekend ? $this->weekend_session_quota : $this->session_quota));
    }

    /** Most sessions one booking can take (on that day). */
    public function maxSessions(?string $date = null): int
    {
        return $this->isPhotobox() ? min(Booking::MAX_PHOTOBOX_SESSIONS, $this->quota($date)) : Booking::MAX_SESSIONS;
    }

    /** Does an add-on / promo limited to $type (null = every studio) apply here? */
    public function accepts(?string $type): bool
    {
        return $type === null || $type === $this->type;
    }

    public function slots()
    {
        return $this->hasMany(Slot::class);
    }

    public function bookings()
    {
        return $this->hasMany(Booking::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('sort_order');
    }
}
