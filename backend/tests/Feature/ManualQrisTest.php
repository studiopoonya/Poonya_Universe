<?php

namespace Tests\Feature;

use App\Models\{ActivityLog, ManualCharge};
use App\Services\PaymentGatewayService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Admin → QRIS Manual and Transaksi: QRIS made by hand for anything outside a booking. */
class ManualQrisTest extends TestCase
{
    private function charge(array $data = []): string
    {
        return $this->asUser($this->staff(['manual_qris']))
            ->postJson('/api/admin/manual-qris', $data + ['amount' => 35000, 'note' => 'Beli frame foto'])
            ->assertCreated()->json('order_id');
    }

    public function test_staff_makes_a_qris_with_a_note_and_it_is_paid_once(): void
    {
        $orderId = $this->charge();
        $this->assertStringStartsWith('SELFSTUDIO-MANUAL-', $orderId);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v2/charge') && $r['transaction_details']['gross_amount'] === 35000);

        // Reopening it (e.g. after a refresh) gives the same code
        $this->getJson("/api/admin/manual-qris/{$orderId}")->assertOk()
            ->assertJson(['status' => 'pending', 'note' => 'Beli frame foto', 'qr_string' => '00020101021226QRISTEST']);

        // Webhook twice + a late "expire": paid once, stays paid
        $this->notifyMidtrans($orderId, 'settlement')->assertOk();
        $this->notifyMidtrans($orderId, 'settlement')->assertOk();
        $this->notifyMidtrans($orderId, 'expire')->assertOk();

        $c = ManualCharge::first();
        $this->assertSame('paid', $c->status);
        $this->assertSame('qris', $c->method);
        $this->assertSame("trx-{$orderId}", $c->gateway_ref);
        $this->assertSame(1, ActivityLog::where('action', 'payment.manual_paid')->count());
        $this->asUser($this->admin())->getJson('/api/admin/notifications')
            ->assertJsonFragment(['action' => 'payment.manual_paid'])->assertJsonPath('items.0.amount', 35000);
    }

    public function test_status_is_read_from_the_gateway_without_a_webhook(): void
    {
        $orderId = $this->charge();
        $this->gatewayStatus = ['transaction_status' => 'settlement', 'payment_type' => 'qris', 'transaction_id' => 'abc'];

        $this->getJson("/api/admin/manual-qris/{$orderId}")->assertJson(['status' => 'paid', 'method' => 'qris']);
        $this->assertSame('abc', ManualCharge::value('gateway_ref'));
    }

    public function test_note_and_amount_are_checked(): void
    {
        $admin = $this->admin();
        foreach ([['amount' => 1000], ['amount' => 1000, 'note' => '   '], ['note' => 'x'], ['amount' => 0, 'note' => 'x'], ['amount' => 10_000_001, 'note' => 'x']] as $bad) {
            $this->asUser($admin)->postJson('/api/admin/manual-qris', $bad)->assertStatus(422);
        }
        $this->assertSame(0, ManualCharge::count());
    }

    public function test_gateway_rejection_leaves_nothing_behind(): void
    {
        $this->midtransDown();
        $this->asUser($this->admin())->postJson('/api/admin/manual-qris', ['amount' => 5000, 'note' => 'x'])
            ->assertStatus(502)->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Gateway menolak:'));
        $this->assertSame(0, ManualCharge::count());
    }

    public function test_list_holds_booking_and_manual_payments(): void
    {
        $paid = $this->book($this->slot($this->studio()));
        $this->notifyMidtrans($paid->order_id, 'settlement');
        $this->book($this->slot($this->studio())); // unpaid booking: not a transaction
        $manual = $this->charge();
        $admin  = $this->admin();

        $get = fn (string $q = '') => $this->asUser($admin)->getJson("/api/admin/transactions?{$q}")->assertOk();

        $this->assertEqualsCanonicalizing([$paid->order_id, $manual], array_column($get()->assertJsonPath('total', 2)->json('data'), 'order_id'));
        $get('type=manual')->assertJsonPath('total', 1)->assertJsonPath('data.0.title', 'Beli frame foto')
            ->assertJsonPath('data.0.detail', 'Staff')->assertJsonPath('data.0.status', 'pending');
        $get('type=booking')->assertJsonPath('total', 1)->assertJsonPath('data.0.title', 'Budi')->assertJsonPath('data.0.amount', 50000);
        $get('search=frame')->assertJsonPath('total', 1)->assertJsonPath('data.0.order_id', $manual);
    }

    public function test_paid_manual_qris_counts_in_reports_and_dashboard(): void
    {
        $b = $this->book($this->slot($this->studio()));
        $this->notifyMidtrans($b->order_id, 'settlement');
        $this->notifyMidtrans($this->charge(['note' => 'Sewa kostum']), 'settlement');
        $this->charge(['note' => 'belum dibayar']);
        $admin = $this->admin();

        $this->asUser($admin)->getJson('/api/admin/reports/finance')->assertOk()
            ->assertJson(['summary' => ['gross' => 85000, 'transactions' => 2, 'online' => 85000, 'online_count' => 2, 'manual' => 35000, 'manual_count' => 1, 'net' => 85000]])
            ->assertJsonPath('by_method', [['method' => 'qris', 'count' => 2, 'total' => 85000]])
            ->assertJsonPath('daily.0.online', 85000)->assertJsonCount(1, 'daily');

        $csv = $this->asUser($admin)->get('/api/admin/reports/finance/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('QRIS manual: Sewa kostum', $csv);
        $this->assertStringNotContainsString('belum dibayar', $csv);

        $this->asUser($admin)->getJson('/api/admin/dashboard')
            ->assertJsonPath('stats.total_revenue', 85000)
            ->assertJsonPath('revenue_by_day', [['date' => today()->toDateString(), 'total' => 85000]]);
    }

    public function test_expired_codes_are_closed_but_late_money_still_counts(): void
    {
        $lost = $this->charge(['note' => 'webhook hilang']);
        $gw   = app(PaymentGatewayService::class);

        // Paid, but the webhook never came
        $this->travel(20)->minutes();
        $this->gatewayStatus = ['transaction_status' => 'settlement', 'payment_type' => 'qris'];
        ManualCharge::closeExpired($gw);
        $this->assertSame('paid', ManualCharge::where('order_id', $lost)->value('status'));

        // Never paid: closed an hour after expiring, not before
        $this->gatewayStatus = null;
        $unpaid = $this->charge(['note' => 'tidak jadi']);
        $status = fn () => ManualCharge::where('order_id', $unpaid)->value('status');
        $this->travel(20)->minutes();
        ManualCharge::closeExpired($gw);
        $this->assertSame('pending', $status());
        $this->travel(60)->minutes();
        ManualCharge::closeExpired($gw);
        $this->assertSame('failed', $status());

        $this->notifyMidtrans($unpaid, 'settlement');
        $this->assertSame('paid', $status());
    }

    public function test_latest_unpaid_code_of_this_account_can_be_reopened(): void
    {
        $cashier = $this->staff(['manual_qris']);
        $make    = fn () => $this->asUser($cashier)->postJson('/api/admin/manual-qris', ['amount' => 5000, 'note' => 'x'])->json('order_id');
        $latest  = fn () => $this->asUser($cashier)->getJson('/api/admin/manual-qris/latest')->assertOk()->json('order_id');

        $this->assertNull($latest());
        $first  = $make();
        $second = $make();
        $this->charge(); // someone else's code
        $this->assertSame($second, $latest());

        $this->notifyMidtrans($second, 'settlement');
        $this->assertSame($first, $latest());
        $this->travel(16)->minutes();
        $this->assertNull($latest()); // expired
    }

    public function test_the_two_pages_have_separate_access(): void
    {
        $cashier = $this->staff(['manual_qris']);
        $this->asUser($cashier)->getJson('/api/admin/transactions')->assertForbidden();
        $this->asUser($cashier)->getJson('/api/admin/manual-qris/latest')->assertOk();

        $finance = $this->staff(['transactions', 'bookings', 'reports']);
        $this->asUser($finance)->getJson('/api/admin/transactions')->assertOk();
        $this->asUser($finance)->postJson('/api/admin/manual-qris', ['amount' => 1000, 'note' => 'x'])->assertForbidden();
    }
}
