<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use App\Support\MailDetails;

/**
 * Queued and sent only after the surrounding DB transaction commits, so a mail
 * failure can never roll back a confirmed payment.
 */
class BookingConfirmed extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  string  $kind  confirmed | rescheduled | onsite (reserved, pay at the studio) */
    public function __construct(private \App\Models\Booking $booking, private string $kind = 'confirmed')
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $booking = $this->booking->loadMissing(['studio', 'slot', 'addons', 'payment']);
        $paid    = $this->kind !== 'onsite' && \App\Services\Receipt::available($booking);
        $amount  = MailDetails::rupiah($booking->payment?->amount);

        $mail = (new MailMessage)
            ->subject(match ($this->kind) {
                'rescheduled' => '🔁 Jadwal Booking Diubah — ',
                'onsite'      => '🧾 Reservasi Bayar di Studio — ',
                default       => '🎉 Booking Dikonfirmasi — ',
            } . config('app.name'))
            ->greeting('Halo, ' . $booking->customer_name . '! 👋')
            ->line(match ($this->kind) {
                'rescheduled' => MailDetails::badge('🔁 Jadwal baru', 'info'),
                'onsite'      => MailDetails::badge('🧾 Bayar di studio', 'warning'),
                default       => MailDetails::badge('✓ Lunas & terkonfirmasi', 'success'),
            })
            ->line(match ($this->kind) {
                'rescheduled' => 'Jadwal booking kamu sudah berhasil diubah. Ini detail barunya:',
                'onsite'      => 'Reservasi kamu sudah tercatat. Pembayaran dilakukan di studio saat kamu datang.',
                default       => 'Yay, pembayaran berhasil dan sesi foto kamu sudah dikonfirmasi! Ini detailnya:',
            })
            ->line(MailDetails::booking($booking, [
                $this->kind === 'onsite' ? 'Bayar di studio' : 'Total dibayar' => $amount,
            ]))
            ->lineIf($this->kind === 'onsite', MailDetails::note('⚠️ Jadwal ini belum terkunci. Kalau ada customer lain yang bayar online lebih dulu, reservasi ini otomatis batal dan kamu dapat email. Mau aman? Bayar via QRIS di halaman Cek Booking.'))
            ->lineIf($paid, '🧾 **Invoice PDF** (cap LUNAS) terlampir di email ini.')
            ->action('Cek / Ubah Jadwal', rtrim(config('app.frontend_url'), '/') . '/cek-booking?order_id=' . urlencode($booking->order_id))
            ->line('Ubah jadwal bisa sekali, paling lambat 24 jam sebelum sesi. **Kebijakan pembatalan:** ' . \App\Services\CancellationPolicy::summary());

        // Personal referral code, once the customer has one (created when the booking was confirmed)
        if ($this->kind !== 'onsite' && $ref = \App\Services\Referral::codeFor($booking->customer_email)) {
            $reward = \App\Services\Referral::settings()['reward_percent'];
            $mail->line(MailDetails::gift(
                '🎁 Ajak teman, dapat diskon!',
                "Temanmu dapat diskon {$ref->value}% untuk booking pertamanya, kamu dapat kode diskon {$reward}% setelah dia bayar.",
                $ref->code,
            ));
        }

        $mail->line('Sampai jumpa di studio! 📸');

        // Paid → the PDF receipt goes along (a broken PDF must never stop the confirmation)
        if ($paid) {
            try {
                $mail->attachData(\App\Services\Receipt::render($booking), \App\Services\Receipt::filename($booking), ['mime' => 'application/pdf']);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $mail;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'booking_id' => $this->booking->id,
            'order_id'   => $this->booking->order_id,
        ];
    }
}
