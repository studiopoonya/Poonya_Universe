<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\{JsonResponse, Request};

/** The activity log page: bookings, payments, admin changes and system errors, newest first. */
class ActivityLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'level'  => ['nullable', 'in:info,warning,error'],
            'type'   => ['nullable', 'in:booking,payment,admin,system'],
            'search' => ['nullable', 'string', 'max:100'],
            'date'   => ['nullable', 'date_format:Y-m-d'],
        ]);

        $logs = ActivityLog::query()
            ->when($request->level, fn ($q) => $q->where('level', $request->level))
            ->when($request->type, fn ($q) => match ($request->type) {
                'booking' => $q->where('action', 'like', 'booking.%'),
                'payment' => $q->where(fn ($q) => $q->where('action', 'like', 'payment.%')->orWhere('action', 'like', 'referral.%')),
                'system'  => $q->where(fn ($q) => $q->where('action', 'like', 'system.%')->orWhere('action', 'like', 'backup.%')),
                'admin'   => $q->whereNotNull('user_id'),
            })
            ->when($request->search, fn ($q) => $q->where(fn ($q) => $q
                ->where('description', 'like', "%{$request->search}%")
                ->orWhere('actor', 'like', "%{$request->search}%")))
            ->when($request->date, fn ($q) => $q->whereDate('created_at', $request->date))
            ->orderByDesc('id')
            ->paginate(30, ['id', 'level', 'action', 'description', 'actor', 'subject_type', 'subject_id', 'properties', 'ip', 'created_at']);

        return response()->json($logs);
    }
}
