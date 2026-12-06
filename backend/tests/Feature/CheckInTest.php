<?php

namespace Tests\Feature;

use App\Models\Booking;
use Tests\TestCase;

/** Check-in at the studio: a booking can be used once. */
class CheckInTest extends TestCase
{
    private function paidToday(): Booking
    {
        $b = $this->book($this->slot($this->studio(), today(), '23:30'));
        $this->notifyMidtrans($b->order_id, 'settlement');

        return $b->fresh();
    }

    public function test_paid_booking_can_be_checked_in_once(): void
    {
        $admin = $this->admin(['name' => 'Kasir']);
        $b     = $this->paidToday();

        $this->asUser($admin)->patchJson("/api/admin/bookings/{$b->id}/check-in")->assertOk();
        $this->assertNotNull($b->fresh()->checked_in_at);
        $this->assertSame('Kasir', $b->fresh()->checked_in_by);

        // Second time: refused, saying when it was used
        $this->asUser($admin)->patchJson("/api/admin/bookings/{$b->id}/check-in")
            ->assertStatus(422)->assertJsonFragment(['message' => $b->fresh()->checkInBlockedReason()]);
    }

    public function test_used_booking_cannot_be_cancelled_or_moved(): void
    {
        $admin = $this->admin();
        $b     = $this->paidToday();
        $this->asUser($admin)->patchJson("/api/admin/bookings/{$b->id}/check-in")->assertOk();

        $this->asUser($admin)->patchJson("/api/admin/bookings/{$b->id}/cancel")->assertStatus(422);
        $this->assertSame('confirmed', $b->fresh()->status);
        $this->assertNotNull($b->fresh()->rescheduleBlockedReason());
    }

    public function test_only_paid_bookings_on_their_day(): void
    {
        $admin  = $this->admin();
        $unpaid = $this->book($this->slot($this->studio(), today(), '23:30'));
        $later  = $this->book($this->slot($this->studio()));
        $this->notifyMidtrans($later->order_id, 'settlement');

        $this->asUser($admin)->patchJson("/api/admin/bookings/{$unpaid->id}/check-in")->assertStatus(422);
        $this->asUser($admin)->patchJson("/api/admin/bookings/{$later->id}/check-in")->assertStatus(422)
            ->assertJsonFragment(['message' => $later->fresh()->checkInBlockedReason()]);
    }

    public function test_calendar_lists_the_months_active_bookings(): void
    {
        $studio = $this->studio(['name' => 'Studio A']);
        $day    = $this->weekday();
        $b      = $this->book($this->slot($studio, $day, '10:00'));
        $gone   = $this->book($this->slot($studio, $day, '11:00'), ['customer_email' => 'x@example.com']);
        $gone->update(['status' => 'cancelled']);

        $res = $this->asUser($this->admin())->getJson('/api/admin/bookings/calendar?month=' . $day->format('Y-m'))->assertOk();

        $this->assertSame([$b->order_id], array_column($res->json(), 'order_id'));
        $res->assertJsonPath('0.studio.name', 'Studio A')->assertJsonPath('0.start_time', '10:00')->assertJsonPath('0.checked_in', false);
    }
}
