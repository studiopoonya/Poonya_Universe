<?php

namespace Tests\Feature;

use App\Models\{Booking, Slot, Studio};
use App\Services\SlotGenerator;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * Photobox: customers pick a day + arrival hour and buy N sessions.
 * An hour is shared by several bookings up to the studio's quota.
 */
class PhotoboxTest extends TestCase
{
    private function photobox(int $quota = 4): Studio
    {
        return $this->studio(['name' => 'Photobox', 'type' => 'photobox', 'session_quota' => $quota, 'price' => 25000]);
    }

    private function hour(Studio $studio, string $start = '14:00'): Slot
    {
        $slot = $this->slot($studio, null, $start);
        $slot->update(['end_time' => Carbon::parse($start)->addHour()->format('H:i:s')]);

        return $slot;
    }

    public function test_day_is_cut_into_hourly_arrival_slots(): void
    {
        $studio = $this->photobox();
        SlotGenerator::forDay($studio, $this->weekday());

        $slots = Slot::where('studio_id', $studio->id)->orderBy('start_time')->get();
        $this->assertSame('09:00:00', $slots[0]->start_time);
        $this->assertSame('10:00:00', $slots[0]->end_time);
        $this->assertSame('10:00:00', $slots[1]->start_time);
    }

    public function test_several_customers_share_an_hour_until_the_quota_is_used(): void
    {
        $studio = $this->photobox(4);
        $slot   = $this->hour($studio);

        $a = $this->book($slot, ['sessions' => 2]);
        $this->assertSame('available', $slot->fresh()->status); // 2 of 4 left
        $this->assertSame(50000, $a->payment->amount);          // 2 × 25.000
        $this->assertNull($a->end_time);                        // arrival time only

        $row = fn () => collect($this->getJson("/api/slots/available?studio_id={$studio->id}&date={$slot->date}")->assertOk()->json())->firstWhere('id', $slot->id);
        $this->assertSame(2, $row()['remaining']);
        $this->assertTrue($row()['is_available']);

        // 3 more don't fit; 2 do
        $this->postJson('/api/bookings', $this->bookingPayload($slot, ['sessions' => 3, 'customer_email' => 'c@example.com']))->assertStatus(409);
        $this->book($slot, ['sessions' => 2, 'customer_email' => 'd@example.com']);

        $this->assertSame('booked', $slot->fresh()->status);
        $this->assertSame(0, $row()['remaining']);
        $this->assertFalse($row()['is_available']);
    }

    public function test_an_expired_payment_gives_the_sessions_back(): void
    {
        $studio = $this->photobox(2);
        $slot   = $this->hour($studio);
        $b      = $this->book($slot, ['sessions' => 2]);
        $this->assertSame('booked', $slot->fresh()->status);

        $this->notifyMidtrans($b->order_id, 'expire');

        $this->assertSame('expired', $b->fresh()->status);
        $this->assertSame('available', $slot->fresh()->status);
    }

    public function test_paying_keeps_the_hour_open_while_sessions_remain(): void
    {
        $studio = $this->photobox(4);
        $slot   = $this->hour($studio);
        $b      = $this->book($slot);

        $this->notifyMidtrans($b->order_id, 'settlement');

        $this->assertSame('confirmed', $b->fresh()->status);
        $this->assertSame('available', $slot->fresh()->status);
    }

    public function test_pay_at_studio_reservations_count_against_the_quota(): void
    {
        $studio = $this->photobox(2);
        $slot   = $this->hour($studio);

        $this->book($slot, ['payment_method' => 'onsite', 'sessions' => 1]);
        $this->book($slot, ['payment_method' => 'onsite', 'sessions' => 1, 'customer_email' => 'x@example.com']);

        $this->assertSame('booked', $slot->fresh()->status);
        $this->postJson('/api/bookings', $this->bookingPayload($slot, ['customer_email' => 'y@example.com']))->assertStatus(409);
    }

    public function test_cancelling_frees_the_sessions(): void
    {
        $studio = $this->photobox(1);
        $slot   = $this->hour($studio);
        $b      = $this->book($slot, ['payment_method' => 'onsite']);
        $this->assertSame('booked', $slot->fresh()->status);

        $this->asUser($this->admin())->patchJson("/api/admin/bookings/{$b->id}/cancel")->assertOk();

        $this->assertSame('available', $slot->fresh()->status);
    }

    public function test_session_count_is_capped_by_the_quota(): void
    {
        $studio = $this->photobox(3);
        $slot   = $this->hour($studio);

        $this->postJson('/api/bookings', $this->bookingPayload($slot, ['sessions' => 4]))->assertStatus(422);
    }

    public function test_a_self_studio_still_allows_at_most_four_sessions(): void
    {
        $slot = $this->slot($this->studio());

        $this->postJson('/api/bookings', $this->bookingPayload($slot, ['sessions' => 5]))->assertStatus(422);
    }

    public function test_reschedule_moves_sessions_between_hours(): void
    {
        $studio = $this->photobox(1);
        $from   = $this->hour($studio, '14:00');
        $to     = $this->hour($studio, '15:00');
        $b      = $this->book($from);
        $this->notifyMidtrans($b->order_id, 'settlement');
        $this->assertSame('booked', $from->fresh()->status);

        $this->postJson('/api/bookings/reschedule', ['order_id' => $b->order_id, 'email' => 'budi@example.com', 'slot_id' => $to->id])->assertOk();

        $this->assertSame('available', $from->fresh()->status);
        $this->assertSame('booked', $to->fresh()->status);
    }

    public function test_email_shows_arrival_time_and_sessions(): void
    {
        $studio = $this->photobox();
        $b      = $this->book($this->hour($studio), ['sessions' => 2]);

        $html = (string) (new \App\Notifications\BookingConfirmed($b))->toMail(new \Illuminate\Notifications\AnonymousNotifiable)->render();

        $this->assertStringContainsString('Jam datang', $html);
        $this->assertStringContainsString('2 sesi photobox', $html);
        $this->assertStringNotContainsString('menit)', $html);
    }

    public function test_admin_can_set_type_and_quota(): void
    {
        $admin  = $this->admin();
        $studio = $this->studio();

        $this->asUser($admin)->putJson("/api/admin/studios/{$studio->id}", ['type' => 'photobox'])->assertStatus(422); // quota required
        $this->asUser($admin)->putJson("/api/admin/studios/{$studio->id}", ['type' => 'photobox', 'session_quota' => 6])->assertOk();

        $this->assertTrue($studio->fresh()->isPhotobox());
        $this->assertSame(6, $studio->fresh()->quota());
    }

    public function test_type_cannot_change_with_upcoming_bookings(): void
    {
        $studio = $this->studio();
        $this->book($this->slot($studio));

        $this->asUser($this->admin())->putJson("/api/admin/studios/{$studio->id}", ['type' => 'photobox', 'session_quota' => 6])->assertStatus(422);
    }

    public function test_weekend_has_its_own_quota(): void
    {
        $studio = $this->studio(['type' => 'photobox', 'session_quota' => 2, 'weekend_session_quota' => 5]);
        $sat = today()->addDays(7); while (! $sat->isSaturday()) $sat->addDay();
        $weekendHour = $this->slot($studio, $sat, '14:00');
        $weekdayHour = $this->hour($studio);

        $this->book($weekendHour, ['sessions' => 4]);                                     // fits 5 on Saturday
        $this->assertSame('available', $weekendHour->fresh()->status);
        $this->postJson('/api/bookings', $this->bookingPayload($weekdayHour, ['sessions' => 3]))->assertStatus(422); // weekday max 2
    }

    public function test_addons_and_promos_can_be_limited_to_one_kind_of_studio(): void
    {
        $print  = \App\Models\Addon::create(['name' => 'Cetak tambahan', 'price' => 10000, 'max_qty' => 5, 'studio_type' => 'photobox', 'is_active' => true]);
        $promo  = \App\Models\PromoCode::create(['code' => 'BOXHEMAT', 'kind' => 'promo', 'studio_type' => 'photobox', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
        $box    = $this->hour($this->photobox());
        $studio = $this->slot($this->studio());

        $q = fn (Slot $slot) => $this->getJson('/api/quote?' . http_build_query(['studio_id' => $slot->studio_id, 'slot_id' => $slot->id, 'promo_code' => 'BOXHEMAT', 'addons' => [$print->id => 1]]))->assertOk();

        $q($box)->assertJsonPath('promo_error', null)->assertJsonPath('addons_error', null)->assertJsonPath('addons_total', 10000);
        $q($studio)->assertJsonPath('promo_error', 'Kode promo ini hanya berlaku untuk Photobox.')
            ->assertJsonPath('addons_total', 0);
        $this->assertNotNull($q($studio)->json('addons_error'));

        $this->getJson('/api/booking-extras')->assertJsonPath('addons.0.studio_type', 'photobox');
    }

    public function test_admin_studio_form_saves_an_edit(): void
    {
        // What the edit form sends: every field, as multipart with _method=PUT
        $studio = $this->studio(['name' => 'Studio A', 'description' => 'Lama']);

        $this->asUser($this->admin())->post("/api/admin/studios/{$studio->id}", [
            '_method' => 'PUT', 'type' => 'photobox', 'session_quota' => '6', 'weekend_session_quota' => '',
            'name' => 'Photobox Ceria', 'description' => 'Baru', 'price' => '25000', 'weekend_price' => '',
            'capacity' => '4', 'color' => '#F59E0B', 'is_active' => '1', 'features' => '',
        ], ['Accept' => 'application/json'])->assertOk();

        $fresh = $studio->fresh();
        $this->assertSame('Photobox Ceria', $fresh->name);
        $this->assertSame(25000, $fresh->price);
        $this->assertTrue($fresh->isPhotobox());

        // And still refused when a required field is blanked
        $this->asUser($this->admin())->putJson("/api/admin/studios/{$studio->id}", ['name' => ''])->assertStatus(422);
    }
}
