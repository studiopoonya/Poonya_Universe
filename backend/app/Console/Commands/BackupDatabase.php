<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\{Activity, DatabaseBackup};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/** Scheduled daily: dump the database, keep the last 14, and optionally email a copy off the server. */
class BackupDatabase extends Command
{
    protected $signature = 'backup:run';

    protected $description = 'Back up the database to storage/app/backups (and email it if set in admin)';

    /** Gmail refuses attachments over 25 MB. */
    private const MAX_EMAIL_BYTES = 20 * 1024 * 1024;

    public function handle(): int
    {
        try {
            $path = DatabaseBackup::run();
        } catch (\Throwable $e) {
            report($e);
            Activity::error('backup.failed', 'Backup database gagal: ' . $e->getMessage());
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $size = round(filesize($path) / 1024, 1);
        $note = '';

        // A copy away from the VPS: if the server dies, the backup isn't lost with it
        if ($to = trim((string) Setting::get('backup_email'))) {
            if (filesize($path) > self::MAX_EMAIL_BYTES) {
                $note = ', terlalu besar untuk email';
            } else {
                try {
                    Mail::raw(
                        "Backup database " . config('app.name') . " tanggal " . now()->format('d-m-Y H:i') . " terlampir.\n\nSimpan email ini. Untuk memulihkan: gunzip -c " . basename($path) . " | mysql -u USER -p NAMA_DATABASE",
                        fn ($m) => $m->to(array_map('trim', explode(',', $to)))->subject('Backup Database ' . config('app.name') . ' — ' . now()->format('d M Y'))->attach($path),
                    );
                    $note = ", dikirim ke {$to}";
                } catch (\Throwable $e) {
                    report($e);
                    $note = ', GAGAL dikirim ke email';
                }
            }
        }

        Activity::log('backup.created', 'Backup database dibuat: ' . basename($path) . " ({$size} KB{$note})", level: str_contains($note, 'GAGAL') ? 'warning' : 'info');
        $this->info("Backup: {$path}");

        return self::SUCCESS;
    }
}
