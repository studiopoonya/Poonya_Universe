<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\DB;

/** "Transaksi": every payment in one list. For the team only; customers see the separate QRIS Manual page. */
class TransactionController extends Controller
{
    /** Booking payments that came in + every manual QRIS, newest first. */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'type'     => ['nullable', 'in:booking,manual'],
            'search'   => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $bookings = DB::table('payments')
            ->join('bookings', 'bookings.id', '=', 'payments.booking_id')
            ->leftJoin('studios', 'studios.id', '=', 'bookings.studio_id')
            ->whereIn('payments.status', ['paid', 'refund_pending', 'refunded'])
            ->where('payments.amount', '>', 0)
            ->select([
                DB::raw("'booking' as type"), 'bookings.order_id', 'bookings.customer_name as title', 'studios.name as detail',
                'payments.amount', 'payments.status', DB::raw('COALESCE(payments.method, payments.gateway) as method'),
                DB::raw('COALESCE(payments.paid_at, payments.created_at) as at'),
            ]);

        $manual = DB::table('manual_charges')
            ->leftJoin('users', 'users.id', '=', 'manual_charges.created_by')
            ->select([
                DB::raw("'manual' as type"), 'manual_charges.order_id', 'manual_charges.note as title', 'users.name as detail',
                'manual_charges.amount', 'manual_charges.status', DB::raw("COALESCE(manual_charges.method, 'qris') as method"),
                DB::raw('COALESCE(manual_charges.paid_at, manual_charges.created_at) as at'),
            ]);

        $source = match ($request->type) {
            'booking' => $bookings,
            'manual'  => $manual,
            default   => $bookings->unionAll($manual),
        };

        $page = DB::query()->fromSub($source, 't')
            ->when($request->search, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('title', 'like', "%{$s}%")->orWhere('order_id', 'like', "%{$s}%")))
            ->orderByDesc('at')->orderByDesc('order_id')
            ->paginate((int) ($request->per_page ?? 20));

        $page->through(function ($r) {
            $r->amount = (int) $r->amount;
            $r->at     = Carbon::parse($r->at)->toIso8601String();

            return $r;
        });

        return response()->json($page);
    }
}
