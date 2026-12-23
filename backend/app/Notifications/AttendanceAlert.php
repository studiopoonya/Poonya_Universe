<?php

namespace App\Notifications;

use App\Models\Attendance;
use App\Support\MailDetails;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

/** Tells the studio a staff member clocked in or out, with the selfie. */
class AttendanceAlert extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  string  $action  in | out */
    public function __construct(private Attendance $attendance, private string $action)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $a    = $this->attendance->loadMissing('employee');
        $in   = $this->action === 'in';
        $time = ($in ? $a->clock_in_at : $a->clock_out_at)?->format('H:i');
        $date = \Carbon\Carbon::parse($a->date)->locale('id')->translatedFormat('l, d F Y');
        $hm   = fn (int $m) => sprintf('%d jam %d menit', intdiv($m, 60), $m % 60);
        $late = $a->late_minutes;
        $early = $in ? 0 : $a->earlyLeaveMinutes();

        $mail = (new MailMessage)
            ->subject(($in ? '🟢 Absen Masuk' : '🏁 Absen Pulang') . " — {$a->employee->name}, {$time}")
            ->greeting($in ? "{$a->employee->name} sudah absen masuk" : "{$a->employee->name} sudah absen pulang")
            ->line(match (true) {
                ! $a->scheduled_start => MailDetails::badge('Di luar jadwal kerja', 'info'),
                $in && $late > 0  => MailDetails::badge("Telat {$late} menit", 'warning'),
                $in               => MailDetails::badge('Tepat waktu', 'success'),
                $early > 0        => MailDetails::badge("Pulang cepat {$early} menit", 'warning'),
                default           => MailDetails::badge('Sesuai jadwal', 'success'),
            })
            ->line(MailDetails::ticket([
                'Nama'      => $a->employee->name,
                'Tanggal'   => $date,
                'Jadwal'    => $a->scheduled_start ? "{$a->scheduled_start} - {$a->scheduled_end}" : 'Di luar jadwal',
                'Masuk'     => $a->clock_in_at?->format('H:i'),
                'Pulang'    => $in ? null : $time,
                'Jam kerja' => $in ? null : (($m = $a->workedMinutes()) !== null ? $hm($m) : null),
            ]));

        if (! $in && $a->report) {
            // One HTML line, so blank lines in the text can't break out of the box
            $text = str_replace(["\r\n", "\r", "\n"], '<br>', e($a->report));
            $mail->line(new HtmlString('<div class="note"><strong>Cerita hari ini</strong><br>' . $text . '</div>'));
        }

        $mail->action('Buka Absen Staff', rtrim(config('app.frontend_url'), '/') . '/admin/attendance');

        // The selfie, so nobody has to open the admin panel to check who was at the tablet
        $photo = $in ? $a->clock_in_photo : $a->clock_out_photo;
        try {
            if ($photo && Storage::disk('local')->exists($photo)) {
                $mail->attachData(Storage::disk('local')->get($photo), 'selfie-' . ($in ? 'masuk' : 'pulang') . '.jpg', ['mime' => 'image/jpeg']);
            }
        } catch (\Throwable $e) {
            report($e); // a missing photo must never stop the email
        }

        return $mail;
    }
}
