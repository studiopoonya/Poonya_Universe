<?php

namespace Tests\Feature;

use App\Notifications\{BookingConfirmed, NewBookingAlert};
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ReceiptTest extends TestCase
{
    public function test_customer_gets_a_pdf_only_once_paid(): void
    {
        $b = $this->book($this->slot($this->studio()));
        $creds = ['order_id' => $b->order_id, 'email' => 'BUDI@example.com'];

        $this->postJson('/api/bookings/receipt', $creds)->assertStatus(422);

        $this->notifyMidtrans($b->order_id, 'settlement');
        $res = $this->postJson('/api/bookings/receipt', $creds)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $name = 'Invoice_' . $b->slot->date . '_1000_Budi_Studio-Tes.pdf';
        $this->assertStringContainsString("filename=\"{$name}\"", $res->headers->get('Content-Disposition'));
    }

    public function test_wrong_email_gets_nothing(): void
    {
        $b = $this->book($this->slot($this->studio()));
        $this->notifyMidtrans($b->order_id, 'settlement');

        $this->postJson('/api/bookings/receipt', ['order_id' => $b->order_id, 'email' => 'other@example.com'])->assertNotFound();
    }

    public function test_admin_downloads_a_cash_receipt(): void
    {
        $admin = $this->admin();
        $id = $this->postJson('/api/bookings', $this->bookingPayload($this->slot($this->studio()), ['payment_method' => 'onsite']))->json('booking_id');

        $this->asUser($admin)->get("/api/admin/bookings/{$id}/receipt")->assertStatus(422);

        $this->asUser($admin)->patchJson("/api/admin/bookings/{$id}/confirm", ['cash_received' => 100000])->assertOk();
        $this->assertStringStartsWith('%PDF', $this->asUser($admin)->get("/api/admin/bookings/{$id}/receipt")->assertOk()->getContent());
    }

    public function test_paid_confirmation_email_carries_the_receipt(): void
    {
        Notification::fake();
        $b = $this->book($this->slot($this->studio()));
        $this->notifyMidtrans($b->order_id, 'settlement');

        Notification::assertSentOnDemand(BookingConfirmed::class, function (BookingConfirmed $n, $c, $who) {
            $mail = $n->toMail($who);

            return count($mail->rawAttachments) === 1 && str_ends_with($mail->rawAttachments[0]['name'], '.pdf');
        });
    }

    public function test_studio_alert_carries_the_invoice_once_paid_but_not_for_pay_at_studio(): void
    {
        Notification::fake();
        $this->admin();
        $b = $this->book($this->slot($this->studio()));
        $this->notifyMidtrans($b->order_id, 'settlement');

        Notification::assertSentOnDemand(NewBookingAlert::class, function (NewBookingAlert $n, $c, $who) {
            $mail = $n->toMail($who);

            return count($mail->rawAttachments) === 1 && str_starts_with($mail->rawAttachments[0]['name'], 'Invoice_');
        });

        // Unpaid reservation: nothing to invoice yet
        Notification::fake();
        $this->postJson('/api/bookings', $this->bookingPayload($this->slot($this->studio(), null, '15:00'), ['payment_method' => 'onsite']))->assertCreated();

        Notification::assertSentOnDemand(NewBookingAlert::class, fn (NewBookingAlert $n, $c, $who) => $n->toMail($who)->rawAttachments === []);
    }
}
