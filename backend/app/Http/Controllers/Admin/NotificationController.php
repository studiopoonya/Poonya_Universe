<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{ActivityLog, Booking};
use Illuminate\Http\{JsonResponse, Request};

/**
 * The bell in the admin panel: money coming in and things the customer did, read from the
 * activity log. "Unread" = newer than the last time this account opened the bell.
 */
class NotificationController extends Controller
{
    /** What's worth a ping. Admin/staff's own actions are left out: they already know. */
    private function events()
    {
        return ActivityLog::query()
            ->where(fn ($q) => $q
                ->whereIn('action', ['booking.paid', 'booking.reserved', 'booking.rescheduled', 'payment.late', 'payment.manual_paid', 'referral.rewarded'])
                ->orWhere(fn ($q) => $q->where('action', 'booking.cancelled')->whereNull('user_id'))); // cancelled by the customer
    }

    public function index(Request $request): JsonResponse
    {
        $seen = $request->user()->notifications_seen_at;

        $items = $this->events()->orderByDesc('id')->limit(20)
            ->get(['id', 'level', 'action', 'description', 'subject_type', 'subject_id', 'properties', 'created_at']);

        // Order IDs for "open in Bookings" links
        $orders = Booking::whereIn('id', $items->where('subject_type', Booking::class)->pluck('subject_id'))->pluck('order_id', 'id');

        return response()->json([
            'unread' => $this->events()->when($seen, fn ($q) => $q->where('created_at', '>', $seen))->count(),
            'items'  => $items->map(fn (ActivityLog $l) => [
                'id'          => $l->id,
                'level'       => $l->level,
                'action'      => $l->action,
                'description' => $l->description,
                'amount'      => $l->properties['amount'] ?? null,
                'order_id'    => $l->subject_type === Booking::class ? $orders[$l->subject_id] ?? null : null,
                'unread'      => ! $seen || $l->created_at->gt($seen),
                'created_at'  => $l->created_at->toIso8601String(),
            ]),
        ]);
    }

    public function read(Request $request): JsonResponse
    {
        $request->user()->forceFill(['notifications_seen_at' => now()])->save();

        return response()->json(['unread' => 0]);
    }
}
