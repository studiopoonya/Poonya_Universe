<?php

namespace App\Notifications;

use App\Models\PromoCode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use App\Support\MailDetails;

/** A friend booked with the customer's referral code: here is their reward. */
class ReferralReward extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private PromoCode $reward, private string $friendName)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $friend = strtok(trim($this->friendName), ' ') ?: 'Temanmu';

        return (new MailMessage)
            ->subject("🎁 Kamu dapat diskon {$this->reward->value}% — " . config('app.name'))
            ->greeting('Terima kasih sudah ajak teman! 💜')
            ->line(MailDetails::badge('🎁 Hadiah referral', 'warning'))
            ->line("{$friend} baru saja booking memakai kode referral kamu. Ini hadiahnya untuk booking kamu berikutnya:")
            ->line(MailDetails::gift(
                "Diskon {$this->reward->value}% · 1× pakai",
                'Berlaku sampai ' . $this->reward->ends_at->locale('id')->translatedFormat('d F Y') . '. Pakai email ini saat booking.',
                $this->reward->code,
            ))
            ->action('Booking Sekarang', rtrim(config('app.frontend_url'), '/') . '/booking');
    }
}
