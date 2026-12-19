<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{ManualCharge, Payment};
use Carbon\Carbon;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\DB;
use App\Support\Csv;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Monthly money report: what came in (online vs cash), what went back out as refunds,
 * and a per-transaction export to match against the Midtrans dashboard (SELFSTUDIO- order IDs).
 *
 * QRIS the team made by hand (Admin → Transaksi) counts as online income, without a studio.
 * Income is counted on the day it was paid; refunds on the day they were returned.
 */
class ReportController extends Controller
{
    /** Money that actually arrived: paid, including payments later flagged/returned as refunds. */
    private const RECEIVED = ['paid', 'refund_pending', 'refunded'];

    public function finance(Request $request): JsonResponse
    {
        [$start, $end] = $this->month($request);

        $received = fn () => Payment::query()
            ->join('bookings', 'bookings.id', '=', 'payments.booking_id')
            ->whereIn('payments.status', self::RECEIVED)
            ->where('payments.amount', '>', 0)
            ->whereBetween('payments.paid_at', [$start, $end]);

        $manual      = fn () => ManualCharge::where('status', 'paid')->whereBetween('paid_at', [$start, $end]);
        $manualTotal = (int) $manual()->sum('amount');
        $manualCount = $manual()->count();

        $channel = "CASE WHEN payments.gateway = 'cash' THEN 'cash' ELSE 'online' END";

        $byChannel = $received()->groupBy(DB::raw($channel))
            ->get([DB::raw("$channel as channel"), DB::raw('COUNT(*) as count'), DB::raw('SUM(payments.amount) as total')])
            ->keyBy('channel');

        $byMethod = $received()->groupBy(DB::raw('COALESCE(payments.method, payments.gateway)'))->orderByDesc('total')
            ->get([DB::raw("COALESCE(payments.method, payments.gateway) as method"), DB::raw('COUNT(*) as count'), DB::raw('SUM(payments.amount) as total')])
            ->concat($manual()->groupBy(DB::raw('COALESCE(method, provider)'))
                ->get([DB::raw('COALESCE(method, provider) as method'), DB::raw('COUNT(*) as count'), DB::raw('SUM(amount) as total')]))
            ->groupBy('method')
            ->map(fn ($rows, $method) => ['method' => $method, 'count' => (int) $rows->sum('count'), 'total' => (int) $rows->sum('total')])
            ->sortByDesc('total')->values();

        $byStudio = $received()->join('studios', 'studios.id', '=', 'bookings.studio_id')
            ->groupBy('studios.id', 'studios.name', 'studios.color')->orderByDesc('total')
            ->get(['studios.name', 'studios.color', DB::raw('COUNT(*) as count'), DB::raw('SUM(payments.amount) as total')])
            ->map(fn ($r) => ['name' => $r->name, 'color' => $r->color, 'count' => (int) $r->count, 'total' => (int) $r->total]);

        $totals = $received()->first([
            DB::raw('COUNT(*) as count'),
            DB::raw('COALESCE(SUM(payments.amount), 0) as gross'),
            DB::raw('COALESCE(SUM(bookings.discount_amount), 0) as discounts'),
            DB::raw('COALESCE(SUM(bookings.addons_amount), 0) as addons'),
        ]);

        // Refunds returned this month (older rows have no refunded_at: their last update is when it was marked)
        $refundedAt = 'COALESCE(payments.refunded_at, payments.updated_at)';
        $refunded = Payment::where('status', 'refunded')->whereBetween(DB::raw($refundedAt), [$start, $end]);
        $refundedTotal = (int) (clone $refunded)->sum(DB::raw('COALESCE(refund_amount, amount)'));

        $daily = collect();
        foreach ($received()->groupBy(DB::raw('DATE(payments.paid_at)'), DB::raw($channel))
                     ->get([DB::raw('DATE(payments.paid_at) as d'), DB::raw("$channel as channel"), DB::raw('SUM(payments.amount) as total')]) as $r) {
            $row = $daily->get($r->d, ['date' => $r->d, 'online' => 0, 'cash' => 0, 'refunds' => 0]);
            $row[$r->channel] = (int) $r->total;
            $daily->put($r->d, $row);
        }
        foreach ($manual()->groupBy(DB::raw('DATE(paid_at)'))->get([DB::raw('DATE(paid_at) as d'), DB::raw('SUM(amount) as total')]) as $r) {
            $row = $daily->get($r->d, ['date' => $r->d, 'online' => 0, 'cash' => 0, 'refunds' => 0]);
            $row['online'] += (int) $r->total;
            $daily->put($r->d, $row);
        }
        foreach ((clone $refunded)->groupBy(DB::raw("DATE($refundedAt)"))->get([DB::raw("DATE($refundedAt) as d"), DB::raw('SUM(COALESCE(refund_amount, amount)) as total')]) as $r) {
            $row = $daily->get($r->d, ['date' => $r->d, 'online' => 0, 'cash' => 0, 'refunds' => 0]);
            $row['refunds'] = (int) $r->total;
            $daily->put($r->d, $row);
        }

        $gross = (int) $totals->gross + $manualTotal;

        return response()->json([
            'month'   => $start->format('Y-m'),
            'summary' => [
                'gross'            => $gross,
                'transactions'     => (int) $totals->count + $manualCount,
                'online'           => (int) ($byChannel['online']->total ?? 0) + $manualTotal,
                'online_count'     => (int) ($byChannel['online']->count ?? 0) + $manualCount,
                'cash'             => (int) ($byChannel['cash']->total ?? 0),
                'cash_count'       => (int) ($byChannel['cash']->count ?? 0),
                'refunded'         => $refundedTotal,
                'net'              => $gross - $refundedTotal,
                'discounts'        => (int) $totals->discounts,
                'addons'           => (int) $totals->addons,
                'manual'           => $manualTotal, // already part of online
                'manual_count'     => $manualCount,
                // Outstanding right now, whatever month the money came in
                'refund_pending'       => (int) Payment::where('status', 'refund_pending')->sum(DB::raw('COALESCE(refund_amount, amount)')),
                'refund_pending_count' => Payment::where('status', 'refund_pending')->count(),
            ],
            'by_method' => $byMethod,
            'by_studio' => $byStudio,
            'daily'     => $daily->sortKeys()->values(),
        ]);
    }

    /** One row per payment received (and per refund returned) — opens in Excel, matches the Midtrans dashboard. */
    public function export(Request $request): StreamedResponse
    {
        [$start, $end] = $this->month($request);

        $rows = Payment::with(['booking.studio', 'booking.slot'])
            ->whereIn('status', self::RECEIVED)->where('amount', '>', 0)
            ->where(fn ($q) => $q->whereBetween('paid_at', [$start, $end])
                ->orWhere(fn ($q) => $q->where('status', 'refunded')->whereBetween(DB::raw('COALESCE(refunded_at, updated_at)'), [$start, $end])))
            ->orderBy('paid_at');

        $manual = ManualCharge::where('status', 'paid')->whereBetween('paid_at', [$start, $end])->orderBy('paid_at');

        return response()->streamDownload(function () use ($rows, $manual) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows names correctly
            fputcsv($out, ['Tanggal Bayar', 'Order ID', 'Customer', 'Studio', 'Tanggal Sesi', 'Kanal', 'Metode', 'Ref. Gateway',
                'Jumlah Masuk', 'Status', 'Refund', 'Tanggal Refund', 'Keterangan'], ';');

            $rows->chunk(500, function ($payments) use ($out) {
                foreach ($payments as $p) {
                    $b = $p->booking;
                    fputcsv($out, [
                        $p->paid_at?->format('Y-m-d H:i'),
                        $b?->order_id,
                        Csv::text($b?->customer_name),
                        Csv::text($b?->studio?->name),
                        $b?->slot?->date,
                        $p->gateway === 'cash' ? 'Tunai' : 'Online (' . $p->gateway . ')',
                        $p->method,
                        $p->gateway_ref,
                        $p->amount,
                        match ($p->status) { 'paid' => 'Lunas', 'refund_pending' => 'Perlu refund', 'refunded' => 'Sudah refund', default => $p->status },
                        in_array($p->status, ['refund_pending', 'refunded'], true) ? ($p->refund_amount ?? $p->amount) : '',
                        $p->status === 'refunded' ? ($p->refunded_at ?? $p->updated_at)?->format('Y-m-d H:i') : '',
                        'Booking',
                    ], ';');
                }
            });

            // QRIS made by hand, listed after the bookings
            $manual->chunk(500, function ($charges) use ($out) {
                foreach ($charges as $c) {
                    fputcsv($out, [$c->paid_at->format('Y-m-d H:i'), $c->order_id, '', '', '', "Online ({$c->provider})", $c->method, $c->gateway_ref,
                        $c->amount, 'Lunas', '', '', 'QRIS manual: ' . $c->note], ';');
                }
            });

            fclose($out);
        }, 'laporan-keuangan-' . $start->format('Y-m') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function month(Request $request): array
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $start = $request->month ? Carbon::createFromFormat('Y-m', $request->month)->startOfMonth() : now()->startOfMonth();

        return [$start, $start->copy()->endOfMonth()];
    }
}
