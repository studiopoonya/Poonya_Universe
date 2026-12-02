<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An add-on as bought: name and price are copied in so later edits never change old bookings. */
class BookingAddon extends Model
{
    protected $fillable = ['booking_id', 'addon_id', 'name', 'price', 'qty'];

    protected function casts(): array
    {
        return ['price' => 'integer', 'qty' => 'integer'];
    }

    public function total(): int
    {
        return $this->price * $this->qty;
    }
}
