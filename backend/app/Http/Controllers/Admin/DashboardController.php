<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Booking, ManualCharge, Payment};
use Carbon\Carbon;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function stats(Request $request): JsonResponse
    {
        Booking::expireStale();

        // ?month=2026-10 to look back; defaults to this month
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $monthStart = $request->month ? Carbon::createFromFormat('Y-m', $request->month)->startOfMonth() : now()->startOfMonth();
        $monthEnd   = $monthStart->copy()->endOfMonth();

        // Money the studio keeps: paid in full, or what's left after a (partial) refund.
        // Counting only status 'paid' dropped the whole payment as soon as any refund was involved.
        $paidInMonth = fn () => Payment::whereIn('payments.status', ['paid', 'refund_pending', 'refunded'])->whereBetween('paid_at', [$monthStart, $monthEnd]);
        $kept = "payments.amount - CASE WHEN payments.status IN ('refund_pending', 'refunded') THEN LEAST(COALESCE(payments.refund_amount, payments.amount), payments.amount) ELSE 0 END";

        // QRIS made by hand for things outside a booking is income too
        $manualInMonth = fn () => ManualCharge::where('status', 'paid')->whereBetween('paid_at', [$monthStart, $monthEnd]);

        $totalBookings = Booking::whereBetween('created_at', [$monthStart, $monthEnd])->count();

        $confirmedBookings = Booking::where('status', 'confirmed')
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->count();

        $upcomingToday = Booking::where('status', 'confirmed')
            ->whereHas('slot', fn ($q) => $q->where('date', today()->toDateString()))
            ->count();

        // Pay-at-studio reservations still to collect, soonest first
        $onsite = Booking::with(['studio', 'slot', 'payment'])
            ->where('bookings.status', 'onsite') // slots has a status column too
            ->join('slots', 'slots.id', '=', 'bookings.slot_id')
            ->orderBy('slots.date')->orderBy('slots.start_time')
            ->limit(20)
            ->get(['bookings.*']);

        $recentBookings = Booking::with(['studio', 'slot', 'payment'])
            ->latest()
            ->limit(10)
            ->get();

        $revenueByDay = $paidInMonth()
            ->select(DB::raw('DATE(paid_at) as date'), DB::raw("SUM($kept) as total"))
            ->groupBy('date')
            ->get()
            ->concat($manualInMonth()->select(DB::raw('DATE(paid_at) as date'), DB::raw('SUM(amount) as total'))->groupBy('date')->get())
            ->groupBy('date')
            ->map(fn ($rows, $date) => ['date' => $date, 'total' => (int) $rows->sum('total')])
            ->sortKeys()->values();

        $revenueByStudio = $paidInMonth()
            ->join('bookings', 'bookings.id', '=', 'payments.booking_id')
            ->join('studios', 'studios.id', '=', 'bookings.studio_id')
            ->groupBy('studios.id', 'studios.name', 'studios.color')
            ->orderByDesc('total')
            ->get(['studios.name', 'studios.color', DB::raw("SUM(CASE WHEN bookings.status = 'confirmed' THEN bookings.sessions ELSE 0 END) as sessions"), DB::raw("SUM($kept) as total")])
            ->map(fn ($r) => ['name' => $r->name, 'color' => $r->color, 'sessions' => (int) $r->sessions, 'total' => (int) $r->total]);

        // Income only for those who may open Laporan Keuangan; null = hidden
        $seesIncome = $request->user()->canOpen('reports');

        return response()->json([
            'month' => $monthStart->format('Y-m'),
            'stats' => [
                'total_revenue'      => $seesIncome ? (int) $paidInMonth()->sum(DB::raw($kept)) + (int) $manualInMonth()->sum('amount') : null,
                'total_bookings'     => $totalBookings,
                'confirmed_bookings' => $confirmedBookings,
                'upcoming_today'     => $upcomingToday,
                'pending_refunds'    => Payment::where('status', 'refund_pending')->count(),
            ],
            'recent_bookings'   => $recentBookings,
            'onsite_bookings'   => $onsite,
            'revenue_by_day'    => $seesIncome ? $revenueByDay : null,
            'revenue_by_studio' => $seesIncome ? $revenueByStudio : null,
            // Admin only: the log shows every staff action and server errors
            'activity'          => $request->user()->isAdmin()
                ? \App\Models\ActivityLog::orderByDesc('id')->limit(12)->get(['id', 'level', 'action', 'description', 'actor', 'created_at'])
                : null,
            'errors_24h'        => $request->user()->isAdmin()
                ? \App\Models\ActivityLog::where('level', 'error')->where('created_at', '>=', now()->subDay())->count()
                : null,
        ]);
    }
}
