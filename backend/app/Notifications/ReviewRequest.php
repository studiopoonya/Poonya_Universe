<?php

namespace App\Notifications;

use App\Models\Setting;
use App\Support\MailDetails;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent the day after a customer came in. */
class ReviewRequest extends Notification implements ShouldQueue
{
    use Queueable;

    public const DEFAULT_MESSAGE = "Gimana sesi fotonya? Semoga kamu suka hasilnya.\n\n"
        . 'Boleh minta waktu satu menit untuk menulis review di Google? Ceritamu membantu kami jadi lebih baik, dan membantu orang lain yang sedang cari tempat foto.';

    /** @param ?string $text body of the email; empty = the saved or default text */
    public function __construct(private string $name, private string $url, private ?string $text = null)
    {
        $this->afterCommit();
    }

    public static function message(): string
    {
        return Setting::get('review_message') ?: self::DEFAULT_MESSAGE;
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Makasih sudah foto di ' . config('app.name') . '! 💜')
            ->greeting('Halo, ' . $this->name . '! 👋')
            ->line(MailDetails::badge('📸 Terima kasih sudah datang', 'brand'))
            ->lines(array_filter(array_map('trim', preg_split('/\R/', $this->text ?: self::message()))))
            ->action('Tulis Review', $this->url)
            ->line('Kalau ada yang kurang, balas saja email ini supaya bisa kami perbaiki.');
    }
}
