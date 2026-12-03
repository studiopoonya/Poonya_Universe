<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Slot, Studio};
use App\Services\SlotGenerator;
use Illuminate\Http\{JsonResponse, Request};

class SlotController extends Controller
{
    public function available(Request $request): JsonResponse
    {
        $request->validate([
            'studio_id' => ['required', 'integer', 'exists:studios,id'],
            'date'      => ['required', 'date', 'after_or_equal:today'],
        ]);

        // Expire unpaid bookings (in case no queue worker ran), then release lapsed locks
        \App\Models\Booking::expireStale();

        // Release expired locks for this studio
        Slot::where('studio_id', $request->studio_id)
            ->where('status', 'locked')
            ->where('locked_until', '<', now())
            ->update(['status' => 'available', 'locked_until' => null]);

        $date  = \Carbon\Carbon::parse($request->date)->startOfDay();
        $query = fn () => Slot::where('studio_id', $request->studio_id)->forDate($date->toDateString());

        // Slots used to exist only after someone ran `slots:generate` by hand, so dates past the
        // last run showed nothing. Fill the day on demand (idempotent: one INSERT IGNORE), within
        // the booking horizon — also restores slots after hours change or a holiday is lifted.
        if ($date->lte(today()->addDays(SlotGenerator::HORIZON_DAYS))) {
            SlotGenerator::forDay(Studio::findOrFail($request->studio_id), $date);
        }

        $studio = Studio::findOrFail($request->studio_id);
        $slots  = $query()->orderBy('start_time')->get();

        // Photobox: an hour is shared — say how many sessions are still free in it
        $used = $studio->isPhotobox() ? \App\Services\SlotBooker::usedBySlot($slots->pluck('id')->all()) : [];

        $slots = $slots->map(function ($slot) use ($studio, $used) {
            $open = $slot->status === 'available' && ! $slot->hasStarted();
            $row  = [
                'id'           => $slot->id,
                'start_time'   => substr($slot->start_time, 0, 5),
                'end_time'     => substr($slot->end_time, 0, 5),
                'is_available' => $open,
            ];
            if ($studio->isPhotobox()) {
                $row['remaining']    = $open ? max(0, $studio->quota($slot->date) - ($used[$slot->id] ?? 0)) : 0;
                $row['is_available'] = $row['remaining'] > 0;
            }

            return $row;
        });

        return response()->json($slots);
    }
}
