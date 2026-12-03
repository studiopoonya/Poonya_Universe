<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Studio extends Model
{
    protected $fillable = [
        'name', 'slug', 'type', 'description', 'price', 'weekend_price', 'capacity', 'session_quota',
        'features', 'thumbnail_url', 'color', 'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'price'         => 'integer',
            'weekend_price' => 'integer',
            'session_quota' => 'integer',
            'features'  => 'array',
            'is_active' => 'boolean',
        ];
    }

    public const TYPES = ['studio', 'photobox'];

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

    /** Photobox sessions sold per arrival hour. */
    public function quota(): int
    {
        return max(1, (int) $this->session_quota);
    }

    /** Most sessions one booking can take. */
    public function maxSessions(): int
    {
        return $this->isPhotobox() ? min(Booking::MAX_PHOTOBOX_SESSIONS, $this->quota()) : Booking::MAX_SESSIONS;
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
