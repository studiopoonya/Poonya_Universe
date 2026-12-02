<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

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
        $booking = $this->booking->loadMissing(['studio', 'slot', 'addons']);
        $slot    = $booking->slot;

        $mail = (new MailMessage)
            ->subject(match ($this->kind) {
                'rescheduled' => 'Jadwal Booking Diubah — ',
                'onsite'      => 'Reservasi Bayar di Tempat — ',
                default       => 'Booking Dikonfirmasi — ',
            } . config('app.name'))
            ->greeting('Halo, ' . $booking->customer_name . '!')
            ->line(match ($this->kind) {
                'rescheduled' => 'Jadwal booking kamu sudah berhasil diubah. Berikut jadwal barunya:',
                'onsite'      => 'Reservasi kamu tercatat. Pembayaran dilakukan di studio saat datang.',
                default       => 'Pembayaran berhasil dan booking kamu sudah dikonfirmasi.',
            })
            ->line("**Studio:** {$booking->studio?->name}")
            ->line('**Tanggal:** ' . \Carbon\Carbon::parse($slot->date)->locale('id')->translatedFormat('l, d F Y'))
            ->line('**Waktu:** ' . $booking->timeRange() . ' WIB (' . ($booking->sessions * 30) . ' menit)')
            ->lineIf($booking->addons->isNotEmpty(), '**Add-on:** ' . $booking->addons->map(fn ($a) => $a->qty > 1 ? "{$a->name} ×{$a->qty}" : $a->name)->implode(', '))
            ->line("**Order ID:** {$booking->order_id}")
            ->lineIf($this->kind === 'onsite', '**Penting:** jadwal ini belum terkunci. Jika ada customer lain yang membayar online lebih dulu, reservasi ini otomatis batal dan kamu akan diberi tahu lewat email.')
            ->action('Cek / Ubah Jadwal', rtrim(config('app.frontend_url'), '/') . '/cek-booking?order_id=' . urlencode($booking->order_id))
            ->line('Ubah jadwal bisa dilakukan sekali, paling lambat 24 jam sebelum sesi.')
            ->line('**Kebijakan pembatalan:** ' . \App\Services\CancellationPolicy::summary());

        // Personal referral code, once the customer has one (created when the booking was confirmed)
        if ($this->kind !== 'onsite' && $ref = \App\Services\Referral::codeFor($booking->customer_email)) {
            $reward = \App\Services\Referral::settings()['reward_percent'];
            $mail->line("🎁 **Ajak teman, dapat diskon!** Bagikan kode **{$ref->code}**: temanmu dapat diskon {$ref->value}% untuk booking pertamanya, dan kamu dapat kode diskon {$reward}% setelah dia bayar.");
        }

        $mail->line('Sampai jumpa di studio!');

        // Paid → the PDF receipt goes along (a broken PDF must never stop the confirmation)
        if ($this->kind !== 'onsite' && \App\Services\Receipt::available($booking)) {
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
