<?php

namespace Tests\Feature;

use App\Models\{Booking, Setting};
use App\Notifications\{BookingReminder, NewBookingAlert, ReviewRequest};
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class BookingNotificationsTest extends TestCase
{
    private function alertedTo(): array
    {
        $to = [];
        Notification::assertSentOnDemand(NewBookingAlert::class, function ($n, $channels, AnonymousNotifiable $who) use (&$to) {
            $to = (array) $who->routes['mail'];

            return true;
        });

        return $to;
    }

    public function test_studio_is_emailed_when_an_online_booking_is_paid(): void
    {
        Notification::fake();
        $this->admin(['email' => 'owner@studio.test']);
        $b = $this->book($this->slot($this->studio()));
        Notification::assertSentOnDemandTimes(NewBookingAlert::class, 0); // not paid yet

        $this->notifyMidtrans($b->order_id, 'settlement')->assertOk();

        $this->assertSame(['owner@studio.test'], $this->alertedTo());
    }

    public function test_studio_is_emailed_for_a_pay_at_studio_reservation_to_the_configured_addresses(): void
    {
        Notification::fake();
        Setting::set('admin_notify_email', 'a@studio.test, b@studio.test');

        $this->postJson('/api/bookings', $this->bookingPayload($this->slot($this->studio()), ['payment_method' => 'onsite']))->assertCreated();

        $this->assertSame(['a@studio.test', 'b@studio.test'], $this->alertedTo());
    }

    public function test_admin_taking_cash_does_not_email_the_studio_again(): void
    {
        $admin = $this->admin();
        $id = $this->postJson('/api/bookings', $this->bookingPayload($this->slot($this->studio()), ['payment_method' => 'onsite']))->json('booking_id');
        Notification::fake();

        $this->asUser($admin)->patchJson("/api/admin/bookings/{$id}/confirm", ['cash_received' => 50000])->assertOk();

        Notification::assertSentOnDemandTimes(NewBookingAlert::class, 0);
    }

    public function test_notify_address_is_validated(): void
    {
        $this->asUser($this->admin())->putJson('/api/admin/mail-settings', [
            'mail_host' => 'smtp.gmail.com', 'mail_port' => 587, 'mail_encryption' => 'tls',
            'mail_from_address' => 'studio@gmail.com', 'admin_notify_email' => 'ok@studio.test, nope',
        ])->assertUnprocessable()->assertJsonValidationErrors('admin_notify_email');
    }

    public function test_reminder_goes_out_once_the_day_before(): void
    {
        $studio   = $this->studio();
        $date     = $this->weekday(10);
        $tomorrow = $this->book($this->slot($studio, $date));
        $this->notifyMidtrans($tomorrow->order_id, 'settlement');
        $later    = $this->book($this->slot($studio, $date->copy()->addDay()->isWeekend() ? $date->copy()->next('Monday') : $date->copy()->addDay()));
        $this->notifyMidtrans($later->order_id, 'settlement');
        $this->app['cache']->store()->flush();
        $unpaid   = $this->book($this->slot($studio, $date, '11:00'));

        Notification::fake();
        $this->travelTo($date->copy()->subDay()->setTime(9, 0));

        $this->artisan('bookings:remind')->assertSuccessful();
        $this->artisan('bookings:remind')->assertSuccessful(); // rerun: nothing new

        Notification::assertSentOnDemandTimes(BookingReminder::class, 1);
        Notification::assertSentOnDemand(BookingReminder::class, fn ($n, $c, $who) => $who->routes['mail'] === $tomorrow->customer_email);
        $this->assertNotNull($tomorrow->fresh()->reminded_at);
        $this->assertNull($later->fresh()->reminded_at);
        $this->assertNull(Booking::find($unpaid->id)->reminded_at);
    }

    public function test_customers_who_came_are_asked_for_a_review_once(): void
    {
        $studio = $this->studio();
        $date   = $this->weekday(10);
        $paid   = function (string $time, string $email) use ($studio, $date) {
            $b = $this->book($this->slot($studio, $date, $time));
            $this->notifyMidtrans($b->order_id, 'settlement');
            $b->fresh()->update(['customer_email' => $email]);

            return $b->fresh();
        };
        $came   = $paid('10:00', 'sari@example.com');
        $again  = $paid('12:00', 'sari@example.com');
        $noShow = $paid('14:00', 'budi@example.com');
        $came->update(['checked_in_at' => $date->copy()->setTime(10, 0)]);
        $again->update(['checked_in_at' => $date->copy()->setTime(12, 0)]);

        Notification::fake();
        $this->travelTo($date->copy()->addDay()->setTime(10, 0));

        $this->artisan('bookings:ask-review')->assertSuccessful(); // off by default
        Notification::assertSentOnDemandTimes(ReviewRequest::class, 0);

        Setting::set('review_url', 'https://g.page/r/abc/review');
        $this->artisan('bookings:ask-review')->assertSuccessful(); // filled in, still off
        Notification::assertSentOnDemandTimes(ReviewRequest::class, 0);
        Setting::set('review_enabled', '1');
        $this->artisan('bookings:ask-review')->assertSuccessful();
        $this->artisan('bookings:ask-review')->assertSuccessful();

        Notification::assertSentOnDemandTimes(ReviewRequest::class, 1);
        Notification::assertSentOnDemand(ReviewRequest::class, fn ($n, $c, $who) => $who->routes['mail'] === 'sari@example.com'
            && $n->toMail($who)->actionUrl === 'https://g.page/r/abc/review');
        $this->assertNull($noShow->fresh()->review_asked_at);
    }

    public function test_review_menu(): void
    {
        $admin = $this->admin();
        $this->asUser($this->staff(['settings']))->getJson('/api/admin/review')->assertForbidden();
        $this->asUser($admin)->getJson('/api/admin/review')->assertOk()->assertJson(['enabled' => false, 'url' => '']);
        $this->putJson('/api/admin/review', ['enabled' => true, 'url' => ''])->assertJsonValidationErrors('url');
        $this->putJson('/api/admin/review', ['enabled' => true, 'url' => 'g.page/r/abc'])->assertJsonValidationErrors('url');
        $this->putJson('/api/admin/review', ['enabled' => true, 'url' => 'https://g.page/r/abc', 'message' => "Baris satu\n\nBaris dua"])->assertOk();
        $this->getJson('/api/admin/review')->assertJson(['enabled' => true, 'url' => 'https://g.page/r/abc', 'message' => "Baris satu\n\nBaris dua"]);

        $mail = (new ReviewRequest('Sari', 'https://g.page/r/abc'))->toMail(new AnonymousNotifiable);
        $this->assertContains('Baris dua', $mail->introLines);

        Notification::fake();
        $this->postJson('/api/admin/review/test', ['to' => 'aku@example.com', 'url' => 'https://g.page/r/abc'])->assertOk();
        Notification::assertSentOnDemandTimes(ReviewRequest::class, 1);
    }

    public function test_notify_address_can_be_saved_while_smtp_comes_from_env(): void
    {
        $admin = $this->admin();
        $this->asUser($admin)->putJson('/api/admin/mail-settings', ['mail_host' => '', 'mail_from_address' => '', 'admin_notify_email' => 'owner@studio.test'])
            ->assertOk();
        $this->assertSame('owner@studio.test', Setting::get('admin_notify_email'));

        $this->asUser($admin)->putJson('/api/admin/mail-settings', ['mail_host' => 'smtp.gmail.com'])
            ->assertUnprocessable()->assertJsonValidationErrors(['mail_port', 'mail_from_address']);
    }

    public function test_settings_page_reports_smtp_from_env(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.gmail.com', 'mail.mailers.smtp.username' => 'studio@gmail.com',
            'mail.mailers.smtp.password' => 'app-password', 'mail.from.address' => 'studio@gmail.com']);

        $this->asUser($this->admin())->getJson('/api/admin/mail-settings')
            ->assertJsonPath('env_smtp', ['host' => 'smtp.gmail.com', 'from' => 'studio@gmail.com'])
            ->assertJsonMissingPath('mail_password');
    }
}
