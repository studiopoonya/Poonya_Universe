<?php

namespace App\Notifications;

use App\Services\Receipt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use App\Support\MailDetails;

/** Tells the customer their booking was cancelled, and what happens to their money. */
class BookingCancelled extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private \App\Models\Booking $booking, private int $refund, private int $paid)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $b = $this->booking->loadMissing(['studio', 'slot', 'addons']);

        return (new MailMessage)
            ->subject('Booking Dibatalkan — ' . config('app.name'))
            ->greeting('Halo, ' . $b->customer_name . '!')
            ->line(MailDetails::badge('✕ Dibatalkan', 'error'))
            ->line('Booking kamu sudah dibatalkan. Ini detailnya:')
            ->line(MailDetails::booking($b, [
                'Refund' => $this->refund > 0 ? MailDetails::rupiah($this->refund) : ($this->paid > 0 ? 'Tidak ada (sesuai kebijakan)' : null),
            ]))
            ->lineIf($this->refund > 0, 'Admin akan menghubungi kamu untuk proses pengembalian dana **' . MailDetails::rupiah($this->refund) . '**.')
            ->lineIf($this->refund === 0 && $this->paid > 0, 'Sesuai kebijakan pembatalan, booking ini tidak mendapat refund.')
            ->action('Booking Jadwal Lain', rtrim(config('app.frontend_url'), '/') . '/booking')
            ->line('Semoga bisa ketemu di lain waktu! 💜');
    }
}
