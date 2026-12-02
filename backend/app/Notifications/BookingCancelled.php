<?php

namespace App\Notifications;

use App\Services\Receipt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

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
        $b = $this->booking->loadMissing(['studio', 'slot']);

        return (new MailMessage)
            ->subject('Booking Dibatalkan — ' . config('app.name'))
            ->greeting('Halo, ' . $b->customer_name . '!')
            ->line('Booking kamu sudah dibatalkan.')
            ->line("**Studio:** {$b->studio?->name}")
            ->line('**Jadwal:** ' . \Carbon\Carbon::parse($b->slot->date)->locale('id')->translatedFormat('l, d F Y') . ', ' . $b->timeRange() . ' WIB')
            ->line("**Order ID:** {$b->order_id}")
            ->lineIf($this->refund > 0, '**Refund:** ' . Receipt::rupiah($this->refund) . '. Admin akan menghubungi kamu untuk proses pengembalian dana.')
            ->lineIf($this->refund === 0 && $this->paid > 0, 'Sesuai kebijakan pembatalan, booking ini tidak mendapat refund.')
            ->action('Booking Jadwal Lain', rtrim(config('app.frontend_url'), '/') . '/booking')
            ->line('Semoga bisa ketemu di lain waktu!');
    }
}
