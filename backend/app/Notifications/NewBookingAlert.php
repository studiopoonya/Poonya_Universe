<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use App\Support\MailDetails;

/** Tells the studio a booking came in (paid online, free promo, pay-at-studio reservation, or moved). */
class NewBookingAlert extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $kind  confirmed | rescheduled | onsite | cancelled (by the customer)
     * @param  int  $refund  cancelled only: what the studio owes back
     */
    public function __construct(private \App\Models\Booking $booking, private string $kind = 'confirmed', private int $refund = 0)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $b = $this->booking->loadMissing(['studio', 'slot', 'payment', 'addons']);
        $p = $b->payment;

        $amount  = MailDetails::rupiah($p?->amount);
        $payment = match (true) {
            $this->kind === 'cancelled' => $this->refund > 0 ? 'Perlu refund ' . MailDetails::rupiah($this->refund) : 'Tidak ada refund',
            $this->kind === 'onsite'    => "Bayar di studio (belum) · {$amount}",
            $p?->method === 'promo'     => 'Gratis (promo 100%)',
            default                     => 'Lunas' . ($p?->method ? ' via ' . strtoupper($p->method) : '') . " · {$amount}",
        };
        $date = \Carbon\Carbon::parse($b->slot->date)->locale('id')->translatedFormat('D d M');

        $mail = (new MailMessage)
            ->subject(match ($this->kind) {
                'rescheduled' => '🔁 Jadwal Diubah',
                'onsite'      => '🧾 Reservasi Baru (Bayar di Studio)',
                'cancelled'   => '❌ Booking Dibatalkan Customer',
                default       => '🎉 Booking Baru',
            } . " — {$b->customer_name}, {$date} " . $b->timeRange())
            ->greeting(match ($this->kind) {
                'rescheduled' => 'Customer mengubah jadwal 🔁',
                'onsite'      => 'Ada reservasi baru! 🧾',
                'cancelled'   => 'Ada booking yang dibatalkan',
                default       => 'Ada booking baru masuk! 🎉',
            })
            ->line(match ($this->kind) {
                'rescheduled' => MailDetails::badge('🔁 Jadwal diubah', 'info'),
                'onsite'      => MailDetails::badge('🧾 Bayar di studio', 'warning'),
                'cancelled'   => MailDetails::badge('✕ Dibatalkan customer', 'error'),
                default       => MailDetails::badge('💰 Pembayaran masuk', 'success'),
            })
            ->line(MailDetails::booking($b, [
                '----'       => true,
                'Customer'   => $b->customer_name,
                'Email'      => $b->customer_email,
                'No. HP'     => $b->customer_phone,
                'Pembayaran' => $payment,
            ]))
            ->lineIf($this->kind === 'cancelled', 'Jadwalnya sudah dibuka lagi untuk customer lain.')
            ->lineIf($this->kind === 'cancelled' && $this->refund > 0, MailDetails::note('💸 Kembalikan ' . MailDetails::rupiah($this->refund) . ' ke customer, lalu tandai "Sudah Refund" di menu Bookings.'))
            ->action('Buka di Admin', rtrim(config('app.frontend_url'), '/') . '/admin/bookings?search=' . urlencode($b->order_id));

        // Paid → the studio gets the same invoice as the customer (a broken PDF must never stop the alert)
        if (! in_array($this->kind, ['onsite', 'cancelled'], true) && \App\Services\Receipt::available($b)) {
            try {
                $mail->attachData(\App\Services\Receipt::render($b), \App\Services\Receipt::filename($b), ['mime' => 'application/pdf']);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $mail;
    }
}
