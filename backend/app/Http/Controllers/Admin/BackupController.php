<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\{Activity, DatabaseBackup};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BackupController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'backups'      => DatabaseBackup::list(),
            'keep'         => DatabaseBackup::KEEP,
            'backup_email' => Setting::get('backup_email'),
        ]);
    }

    public function store(): JsonResponse
    {
        $code = Artisan::call('backup:run');
        abort_if($code !== 0, 500, 'Backup gagal. Cek Log Aktivitas untuk detailnya.');

        return response()->json(['message' => 'Backup selesai.', 'backups' => DatabaseBackup::list()]);
    }

    public function settings(Request $request): JsonResponse
    {
        $data = $request->validate(['backup_email' => ['nullable', 'string', 'max:255']]);
        $emails = array_filter(array_map('trim', explode(',', (string) ($data['backup_email'] ?? ''))));
        foreach ($emails as $e) {
            abort_unless(filter_var($e, FILTER_VALIDATE_EMAIL), 422, "Email tidak valid: {$e}");
        }

        Setting::set('backup_email', implode(', ', $emails) ?: null);
        Activity::log('backup.settings', $emails ? 'Backup harian dikirim ke ' . implode(', ', $emails) : 'Kirim backup ke email dimatikan');

        return response()->json(['message' => 'Disimpan.']);
    }

    public function download(string $name): BinaryFileResponse
    {
        $path = DatabaseBackup::path($name);
        abort_unless($path, 404, 'File backup tidak ditemukan.');
        Activity::log('backup.downloaded', "Backup {$name} diunduh");

        return response()->download($path);
    }
}
