<?php

namespace Tests\Feature;

use App\Models\{ActivityLog, Addon, Booking, PromoCode, Setting};
use App\Notifications\{BookingCancelled, NewBookingAlert, ReferralReward};
use App\Services\DatabaseBackup;
use Illuminate\Support\Facades\{Cache, File, Notification};
use Tests\TestCase;

/** Add-ons, referrals, cancellation policy, finance report, activity log, backups and health. */
class GrowthFeaturesTest extends TestCase
{
    private function addon(array $attrs = []): Addon
    {
        return Addon::create($attrs + ['name' => 'Cetak 4R', 'price' => 10000, 'max_qty' => 5, 'is_active' => true]);
    }

    // ── Add-ons ────────────────────────────────────────────────────────────

    public function test_addons_are_priced_stored_and_kept_out_of_the_promo(): void
    {
        $print = $this->addon();
        PromoCode::create(['code' => 'HALF', 'type' => 'percent', 'value' => 50, 'is_active' => true]);
        $slot = $this->slot($this->studio());

        $this->getJson("/api/quote?studio_id={$slot->studio_id}&slot_id={$slot->id}&promo_code=HALF&addons[{$print->id}]=2")
            ->assertOk()->assertJson(['base_price' => 50000, 'discount' => 25000, 'addons_total' => 20000, 'total' => 45000]);

        $b = $this->book($slot, ['promo_code' => 'HALF', 'addons' => [$print->id => 2]]);
        $this->assertSame(45000, $b->payment->amount);
        $this->assertSame(20000, $b->addons_amount);
        $this->assertSame(50000, $b->sessionsPrice());
        $this->assertDatabaseHas('booking_addons', ['booking_id' => $b->id, 'name' => 'Cetak 4R', 'price' => 10000, 'qty' => 2]);

        // Renaming the add-on later never changes what the booking bought
        $print->update(['name' => 'Cetak Baru', 'price' => 99000]);
        $this->assertSame('Cetak 4R', $b->addons()->first()->name);
    }

    public function test_extra_person_addon_example_from_the_studio(): void
    {
        // Self Studio 59k includes 2 people; +20k per person; +12k per extra print
        $studio = $this->studio(['price' => 59000, 'capacity' => 2]);
        $person = $this->addon(['name' => 'Tambah Orang', 'price' => 20000, 'max_qty' => 4, 'adds_people' => true, 'studio_type' => 'studio']);
        $print  = $this->addon(['name' => 'Tambah Print', 'price' => 12000, 'max_qty' => 10, 'studio_type' => 'studio']);
        $this->addon(['name' => 'Orang photobox', 'max_qty' => 3, 'adds_people' => true, 'studio_type' => 'photobox']);
        $this->addon(['name' => 'Orang nonaktif', 'max_qty' => 3, 'adds_people' => true, 'is_active' => false]);
        $slot = $this->slot($studio);

        // 4 people = 99k; with 2 more prints = 123k
        $this->getJson("/api/quote?studio_id={$studio->id}&slot_id={$slot->id}&addons[{$person->id}]=2")->assertJson(['total' => 99000]);
        $this->getJson("/api/quote?studio_id={$studio->id}&slot_id={$slot->id}&addons[{$person->id}]=2&addons[{$print->id}]=2")->assertJson(['total' => 123000]);

        // Cards can say "2–6 orang": only active extra-person add-ons for this kind of studio count
        $this->getJson('/api/studios')->assertJsonPath('0.capacity', 2)->assertJsonPath('0.extra_people', 4);
        $this->getJson('/api/booking-extras')->assertJsonFragment(['name' => 'Tambah Orang', 'adds_people' => true]);
    }

    public function test_inactive_or_too_many_addons_are_refused(): void
    {
        $slot  = $this->slot($this->studio());
        $off   = $this->addon(['is_active' => false]);
        $one   = $this->addon(['max_qty' => 1]);

        $this->postJson('/api/bookings', $this->bookingPayload($slot, ['addons' => [$off->id => 1]]))->assertStatus(422);
        $this->postJson('/api/bookings', $this->bookingPayload($slot, ['addons' => [$one->id => 3]]))->assertStatus(422);
        $this->getJson('/api/booking-extras')->assertOk()->assertJsonCount(1, 'addons')->assertJsonPath('addons.0.id', $one->id);
    }

    public function test_reschedule_price_check_ignores_addons(): void
    {
        $studio = $this->studio();
        $b = $this->book($this->slot($studio), ['addons' => [$this->addon()->id => 1], 'customer_email' => 'rina@example.com']);
        $this->notifyMidtrans($b->order_id, 'settlement');
        $new = $this->slot($studio, null, '15:00');

        $this->postJson('/api/bookings/reschedule', ['order_id' => $b->order_id, 'email' => 'rina@example.com', 'slot_id' => $new->id])->assertOk();
    }

    public function test_admin_manages_addons_with_permission(): void
    {
        $this->asUser($this->staff(['bookings']))->postJson('/api/admin/addons', ['name' => 'X', 'price' => 1, 'max_qty' => 1])->assertForbidden();

        $admin = $this->admin();
        $id = $this->asUser($admin)->postJson('/api/admin/addons', ['name' => 'Kostum', 'price' => 15000, 'max_qty' => 1, 'is_active' => true])
            ->assertCreated()->json('id');
        $this->asUser($admin)->putJson("/api/admin/addons/{$id}", ['name' => 'Kostum', 'price' => 20000, 'max_qty' => 2])->assertOk()->assertJsonPath('price', 20000);
        $this->assertDatabaseHas('activity_logs', ['action' => 'addon.updated']);
    }

    // ── Referral ───────────────────────────────────────────────────────────

    private function enableReferral(): void
    {
        $this->asUser($this->admin())->putJson('/api/admin/referral', ['enabled' => true, 'friend_percent' => 10, 'reward_percent' => 20])->assertOk();
    }

    public function test_referral_code_rewards_the_owner_once_the_friend_pays(): void
    {
        Notification::fake();
        $this->enableReferral();
        $studio = $this->studio();

        $owner = $this->book($this->slot($studio), ['customer_email' => 'owner@example.com', 'customer_name' => 'Sari Dewi']);
        $this->notifyMidtrans($owner->order_id, 'settlement');
        $code = PromoCode::where('kind', 'referral')->where('owner_email', 'owner@example.com')->firstOrFail();
        $this->assertStringStartsWith('REF-SARIDE', $code->code);

        // Shown on Cek Booking
        $this->postJson('/api/bookings/lookup', ['order_id' => $owner->order_id, 'email' => 'owner@example.com'])->assertJsonPath('referral_code', $code->code);

        $friend = $this->book($this->slot($studio, null, '13:00'), ['customer_email' => 'friend@example.com', 'promo_code' => $code->code]);
        $this->assertSame(45000, $friend->payment->amount); // 10% off
        $this->notifyMidtrans($friend->order_id, 'settlement');
        $this->notifyMidtrans($friend->order_id, 'settlement'); // repeat webhook: still one reward

        $rewards = PromoCode::where('kind', 'reward')->get();
        $this->assertCount(1, $rewards);
        $this->assertSame('owner@example.com', $rewards[0]->owner_email);
        $this->assertSame(20, $rewards[0]->value);
        Notification::assertSentOnDemand(ReferralReward::class, fn ($n, $c, $who) => $who->routes['mail'] === 'owner@example.com');

        // The reward works only for its owner, once
        $slot = $this->slot($studio, null, '16:00');
        $this->postJson('/api/bookings', $this->bookingPayload($slot, ['customer_email' => 'friend@example.com', 'promo_code' => $rewards[0]->code]))->assertStatus(422);
        $this->book($slot, ['customer_email' => 'owner@example.com', 'promo_code' => $rewards[0]->code]);
        $this->assertSame('Kuota kode promo sudah habis.', $rewards[0]->fresh()->unusableReason());
    }

    public function test_cancelling_the_referred_booking_voids_its_unused_reward(): void
    {
        Notification::fake();
        $this->enableReferral();
        $studio = $this->studio();
        $owner = $this->book($this->slot($studio), ['customer_email' => 'owner@example.com']);
        $this->notifyMidtrans($owner->order_id, 'settlement');
        $code = PromoCode::where('kind', 'referral')->value('code');

        $friend = $this->book($this->slot($studio, $this->weekday(12), '13:00'), ['customer_email' => 'alt@example.com', 'promo_code' => $code]);
        $this->notifyMidtrans($friend->order_id, 'settlement');
        $reward = PromoCode::where('kind', 'reward')->firstOrFail();

        $this->postJson('/api/bookings/cancel', ['order_id' => $friend->order_id, 'email' => 'alt@example.com'])->assertOk();
        $this->assertFalse($reward->fresh()->is_active);
    }

    public function test_referral_code_is_not_for_its_owner_or_returning_customers(): void
    {
        $this->enableReferral();
        $studio = $this->studio();
        $owner = $this->book($this->slot($studio), ['customer_email' => 'owner@example.com']);
        $this->notifyMidtrans($owner->order_id, 'settlement');
        $code = PromoCode::where('kind', 'referral')->value('code');

        $this->postJson('/api/bookings', $this->bookingPayload($this->slot($studio, null, '13:00'), ['customer_email' => 'OWNER@example.com', 'promo_code' => $code]))
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'sendiri'));

        $old = $this->book($this->slot($studio, null, '14:00'), ['customer_email' => 'old@example.com']);
        $this->notifyMidtrans($old->order_id, 'settlement');
        $this->postJson('/api/bookings', $this->bookingPayload($this->slot($studio, null, '15:00'), ['customer_email' => 'old@example.com', 'promo_code' => $code]))
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'customer baru'));
    }

    public function test_referral_off_means_no_codes_and_existing_ones_stop_working(): void
    {
        $studio = $this->studio();
        $b = $this->book($this->slot($studio));
        $this->notifyMidtrans($b->order_id, 'settlement');
        $this->assertSame(0, PromoCode::where('kind', 'referral')->count()); // off by default

        $this->enableReferral();
        $b2 = $this->book($this->slot($studio, null, '13:00'), ['customer_email' => 'x@example.com']);
        $this->notifyMidtrans($b2->order_id, 'settlement');
        $code = PromoCode::where('kind', 'referral')->firstOrFail();

        $this->asUser($this->admin())->putJson('/api/admin/referral', ['enabled' => false, 'friend_percent' => 10, 'reward_percent' => 20])->assertOk();
        $this->assertFalse($code->fresh()->is_active);
        // Referral codes never show in the normal promo list
        $this->asUser($this->admin())->getJson('/api/admin/promo-codes')->assertJsonCount(0);
    }

    // ── Cancellation policy ────────────────────────────────────────────────

    private function paidBooking(int $daysAhead, string $start = '10:00'): Booking
    {
        $b = $this->book($this->slot($this->studio(), $this->weekday($daysAhead), $start), ['customer_email' => 'rina@example.com']);
        $this->notifyMidtrans($b->order_id, 'settlement');

        return $b->fresh();
    }

    public function test_customer_cancel_far_ahead_gets_a_full_refund(): void
    {
        Notification::fake();
        $this->admin();
        $b = $this->paidBooking(10);
        $creds = ['order_id' => $b->order_id, 'email' => 'rina@example.com'];

        $this->postJson('/api/bookings/lookup', $creds)->assertJsonPath('cancel.allowed', true)->assertJsonPath('cancel.refund_amount', 50000);
        $this->postJson('/api/bookings/cancel', $creds)->assertOk()->assertJsonPath('status', 'cancelled');

        $b->refresh();
        $this->assertSame('customer', $b->cancelled_by);
        $this->assertSame('refund_pending', $b->payment->status);
        $this->assertSame(50000, $b->payment->refund_amount);
        $this->assertSame('available', $b->slot->fresh()->status);
        Notification::assertSentOnDemand(BookingCancelled::class);
        Notification::assertSentOnDemand(NewBookingAlert::class, fn (NewBookingAlert $n, $c, $who) => str_contains($n->toMail($who)->subject, 'Dibatalkan'));

        $this->postJson('/api/bookings/cancel', $creds)->assertStatus(422); // only once
    }

    public function test_late_cancellations_get_partial_or_no_refund(): void
    {
        // 30 hours ahead → between 24 and 48: 50%
        $soon = now()->addHours(30)->startOfHour();
        $b = $this->book($this->slot($this->studio(), $soon->copy()->startOfDay(), $soon->format('H:00')), ['customer_email' => 'rina@example.com']);
        $this->notifyMidtrans($b->order_id, 'settlement');
        $this->postJson('/api/bookings/cancel', ['order_id' => $b->order_id, 'email' => 'rina@example.com'])->assertOk();
        $this->assertSame(25000, $b->fresh()->payment->refund_amount);

        // 5 hours ahead → no refund, money stays paid, slot freed
        $soon = now()->addHours(5)->startOfHour();
        $b = $this->book($this->slot($this->studio(), $soon->copy()->startOfDay(), $soon->format('H:00')), ['customer_email' => 'rina@example.com']);
        $this->notifyMidtrans($b->order_id, 'settlement');
        $this->postJson('/api/bookings/cancel', ['order_id' => $b->order_id, 'email' => 'rina@example.com'])->assertOk();
        $this->assertSame('paid', $b->fresh()->payment->status);
        $this->assertSame('cancelled', $b->fresh()->status);
    }

    public function test_policy_follows_settings_and_can_be_switched_off(): void
    {
        $admin = $this->admin();
        $this->asUser($admin)->putJson('/api/admin/settings', [
            'cancel_customer_enabled' => true, 'cancel_full_refund_hours' => 72, 'cancel_partial_refund_hours' => 24, 'cancel_partial_refund_percent' => 25,
        ])->assertOk();
        $this->assertStringContainsString('≥ 72 jam', \App\Services\CancellationPolicy::summary());

        $this->asUser($admin)->putJson('/api/admin/settings', ['cancel_full_refund_hours' => 10, 'cancel_partial_refund_hours' => 20])->assertStatus(422);

        $this->asUser($admin)->putJson('/api/admin/settings', ['cancel_customer_enabled' => false])->assertOk();
        $b = $this->paidBooking(10);
        $this->postJson('/api/bookings/cancel', ['order_id' => $b->order_id, 'email' => 'rina@example.com'])->assertStatus(422);
    }

    public function test_admin_cancel_can_set_the_refund_and_mark_it_returned(): void
    {
        $admin = $this->admin();
        $b = $this->paidBooking(10);

        $this->asUser($admin)->getJson("/api/admin/bookings/{$b->id}")->assertJsonPath('cancel_preview.refund_amount', 50000);
        $this->asUser($admin)->patchJson("/api/admin/bookings/{$b->id}/cancel", ['refund_amount' => 30000])->assertOk();
        $this->assertSame(30000, $b->fresh()->payment->refund_amount);

        $this->asUser($admin)->patchJson("/api/admin/bookings/{$b->id}/refunded")->assertOk();
        $this->assertNotNull($b->fresh()->payment->refunded_at);
    }

    // ── Finance report ─────────────────────────────────────────────────────

    public function test_finance_report_splits_online_cash_and_refunds(): void
    {
        $admin = $this->admin();
        $online = $this->paidBooking(10);
        $refunded = $this->paidBooking(10, '13:00');

        $cashId = $this->postJson('/api/bookings', $this->bookingPayload($this->slot($this->studio()), ['payment_method' => 'onsite']))->json('booking_id');
        $this->asUser($admin)->patchJson("/api/admin/bookings/{$cashId}/confirm", ['cash_received' => 50000])->assertOk();

        $this->asUser($admin)->patchJson("/api/admin/bookings/{$refunded->id}/cancel", ['refund_amount' => 20000])->assertOk();
        $this->asUser($admin)->patchJson("/api/admin/bookings/{$refunded->id}/refunded")->assertOk();

        $this->asUser($admin)->getJson('/api/admin/reports/finance')->assertOk()->assertJson(['summary' => [
            'gross' => 150000, 'online' => 100000, 'online_count' => 2, 'cash' => 50000, 'cash_count' => 1,
            'refunded' => 20000, 'net' => 130000, 'refund_pending' => 0,
        ]]);

        $csv = $this->asUser($admin)->get('/api/admin/reports/finance/export')->assertOk()->streamedContent();
        $this->assertStringContainsString($online->order_id, $csv);
        $this->assertStringContainsString('Sudah refund', $csv);

        $this->asUser($this->staff(['bookings']))->getJson('/api/admin/reports/finance')->assertForbidden();
        $this->asUser($this->staff(['reports']))->getJson('/api/admin/reports/finance')->assertOk();
    }

    public function test_dashboard_revenue_keeps_what_was_not_refunded(): void
    {
        $admin = $this->admin();
        $this->paidBooking(10);
        $partly = $this->paidBooking(10, '13:00');
        $this->asUser($admin)->patchJson("/api/admin/bookings/{$partly->id}/cancel", ['refund_amount' => 20000])->assertOk();

        // 50.000 kept in full + 30.000 left after refunding 20.000
        $this->asUser($admin)->getJson('/api/admin/dashboard')->assertJsonPath('stats.total_revenue', 80000);
        $this->asUser($admin)->patchJson("/api/admin/bookings/{$partly->id}/refunded")->assertOk();
        $this->asUser($admin)->getJson('/api/admin/dashboard')->assertJsonPath('stats.total_revenue', 80000)
            ->assertJsonPath('revenue_by_studio.0.sessions', 1);
    }

    public function test_exports_neutralise_spreadsheet_formulas(): void
    {
        $admin = $this->admin();
        $b = $this->book($this->slot($this->studio()), ['customer_name' => '=HYPERLINK("http://evil")']);
        $this->notifyMidtrans($b->order_id, 'settlement');

        $bookings = $this->asUser($admin)->get('/api/admin/bookings/export')->streamedContent();
        $finance  = $this->asUser($admin)->get('/api/admin/reports/finance/export')->streamedContent();
        foreach ([$bookings, $finance] as $csv) {
            $this->assertStringContainsString("'=HYPERLINK", $csv);
            $this->assertStringNotContainsString(';"=HYPERLINK', $csv);
        }
    }

    // ── Activity log ───────────────────────────────────────────────────────

    public function test_activity_log_records_who_did_what_and_is_admin_only(): void
    {
        $admin = $this->admin(['name' => 'Yodi']);
        $b = $this->paidBooking(10);

        $this->asUser($admin)->postJson('/api/admin/promo-codes', ['code' => 'NEW10', 'type' => 'percent', 'value' => 10, 'is_active' => true])->assertCreated();

        $this->assertDatabaseHas('activity_logs', ['action' => 'booking.created', 'subject_id' => $b->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'booking.paid', 'subject_id' => $b->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'promo.created', 'actor' => 'Yodi']);

        $this->asUser($admin)->getJson('/api/admin/activity-logs?type=booking')->assertOk()->assertJsonPath('total', 2);
        $this->asUser($admin)->getJson('/api/admin/dashboard')->assertJsonPath('activity.0.action', 'promo.created');

        $staff = $this->staff(['bookings', 'dashboard']);
        $this->asUser($staff)->getJson('/api/admin/activity-logs')->assertForbidden();
        $this->asUser($staff)->getJson('/api/admin/dashboard')->assertJsonPath('activity', null);
    }

    public function test_bell_shows_payments_and_customer_actions_until_read(): void
    {
        $admin = $this->admin();
        $paid = $this->paidBooking(10);
        $this->postJson('/api/bookings', $this->bookingPayload($this->slot($this->studio(), null, '15:00'), ['payment_method' => 'onsite']))->assertCreated();
        $this->asUser($admin)->postJson('/api/admin/promo-codes', ['code' => 'X1', 'type' => 'percent', 'value' => 5, 'is_active' => true]); // own action: no ping

        $res = $this->asUser($admin)->getJson('/api/admin/notifications')->assertOk()->assertJsonPath('unread', 2);
        $this->assertSame(['booking.reserved', 'booking.paid'], array_column($res->json('items'), 'action'));
        $this->assertSame($paid->order_id, $res->json('items.1.order_id'));
        $this->assertSame(50000, $res->json('items.1.amount'));

        $this->asUser($admin)->postJson('/api/admin/notifications/read')->assertOk();
        $this->asUser($admin)->getJson('/api/admin/notifications')->assertJsonPath('unread', 0)->assertJsonPath('items.0.unread', false);

        // Per account, and only for staff who may see bookings
        $this->asUser($this->staff(['bookings']))->getJson('/api/admin/notifications')->assertJsonPath('unread', 2);
        $this->asUser($this->staff(['studios']))->getJson('/api/admin/notifications')->assertForbidden();
    }

    public function test_server_errors_are_logged_and_emailed_once_an_hour(): void
    {
        $this->admin();

        // Same error from the same place twice → one email (throttle is per error location)
        foreach ([1, 2] as $_) report(new \RuntimeException('Boom'));

        $this->assertSame(2, ActivityLog::where('level', 'error')->count());
        $sent = app('mailer')->getSymfonyTransport()->messages(); // MAIL_MAILER=array in phpunit.xml
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Boom', $sent[0]->getOriginalMessage()->getTextBody());
    }

    // ── Backups & health ───────────────────────────────────────────────────

    public function test_backup_creates_a_restorable_file_and_downloads_safely(): void
    {
        $this->paidBooking(10);
        $admin = $this->admin();

        $list = $this->asUser($admin)->postJson('/api/admin/backups')->assertOk()->json('backups');
        $name = $list[0]['name'];
        $sql  = gzdecode(file_get_contents(DatabaseBackup::path($name)));
        $this->assertStringContainsString('CREATE TABLE `bookings`', $sql);
        $this->assertStringContainsString('INSERT INTO `bookings`', $sql);
        $this->assertStringContainsString('rina@example.com', $sql);

        $this->asUser($admin)->get("/api/admin/backups/{$name}/download")->assertOk();
        $this->asUser($admin)->get('/api/admin/backups/..%2F.env/download')->assertNotFound();
        $this->asUser($this->staff(['settings']))->getJson('/api/admin/backups')->assertForbidden();

        File::delete(DatabaseBackup::path($name));
    }

    public function test_health_reports_a_stopped_scheduler_or_queue(): void
    {
        $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('checks.scheduler', false);

        Cache::put('heartbeat:scheduler', now()->timestamp);
        config(['queue.default' => 'database']);
        $this->getJson('/api/health')->assertOk()->assertJsonPath('status', 'ok');

        \DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subMinutes(30)->timestamp, 'created_at' => now()->subMinutes(30)->timestamp]);
        $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('checks.queue_worker', false);
    }
}
