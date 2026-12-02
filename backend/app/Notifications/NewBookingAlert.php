<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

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

        $amount  = 'Rp ' . number_format((int) $p?->amount, 0, ',', '.');
        $payment = match (true) {
            $this->kind === 'cancelled' => $this->refund > 0
                ? '⚠️ Perlu refund ' . \App\Services\Receipt::rupiah($this->refund) . ' (cek menu Bookings → Refund)'
                : 'Tidak ada refund',
            $this->kind === 'onsite' => "Bayar di studio (belum dibayar) — {$amount}",
            $p?->method === 'promo'  => 'Gratis (promo 100%)',
            default                  => 'Lunas online' . ($p?->method ? ' via ' . strtoupper($p->method) : '') . " — {$amount}",
        };

        $mail = (new MailMessage)
            ->subject(match ($this->kind) {
                'rescheduled' => '🔁 Jadwal Diubah',
                'cancelled'   => '❌ Booking Dibatalkan Customer',
                'onsite'      => '🧾 Reservasi Baru (Bayar di Studio)',
                default       => '🎉 Booking Baru',
            } . " — {$b->customer_name}, " . \Carbon\Carbon::parse($b->slot->date)->locale('id')->translatedFormat('D d M') . ' ' . $b->timeRange())
            ->greeting(match ($this->kind) {
                'rescheduled' => 'Customer mengubah jadwal booking.',
                'cancelled'   => 'Customer membatalkan booking. Jadwalnya sudah dibuka lagi.',
                'onsite'      => 'Ada reservasi baru, bayar di studio.',
                default       => 'Ada booking baru masuk!',
            })
            ->line("**Studio:** {$b->studio?->name}")
            ->line('**Jadwal:** ' . \Carbon\Carbon::parse($b->slot->date)->locale('id')->translatedFormat('l, d F Y') . ', ' . $b->timeRange() . ' WIB (' . ($b->sessions * 30) . ' menit)')
            ->line("**Customer:** {$b->customer_name}")
            ->line("**Email:** {$b->customer_email}")
            ->lineIf((bool) $b->customer_phone, "**No. HP:** {$b->customer_phone}")
            ->lineIf($b->addons->isNotEmpty(), '**Add-on:** ' . $b->addons->map(fn ($a) => $a->qty > 1 ? "{$a->name} ×{$a->qty}" : $a->name)->implode(', '))
            ->line("**Pembayaran:** {$payment}")
            ->line("**Order ID:** {$b->order_id}")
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
