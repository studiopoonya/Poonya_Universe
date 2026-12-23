<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Attendance, AttendanceDevice, Booking, Employee};
use App\Notifications\AttendanceAlert;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\{DB, Hash, Notification, RateLimiter, Storage};

/** The clock-in page on the studio tablet. No login: only a tablet registered by an admin gets in. */
class AttendanceKioskController extends Controller
{
    private const PIN_TRIES        = 5;
    private const PIN_LOCK_SECONDS = 300;
    private const REPORT_MAX       = 1000;

    public function index(Request $request): JsonResponse
    {
        $this->device($request);
        $date   = Attendance::workday();
        $rows   = Attendance::where('date', $date)->get()->keyBy('employee_id');
        $closed = Employee::closedDates($date, $date);

        // Staff signed in to the admin panel in this browser: the page opens on their own name
        $user = auth('sanctum')->user();
        $me   = $user?->role === 'staff'
            ? ['name' => $user->name, 'employee_id' => $user->employee?->is_active ? $user->employee->id : null]
            : null;

        return response()->json([
            'now'       => now()->toIso8601String(),
            'me'        => $me,
            'employees' => Employee::where('is_active', true)->orderBy('name')->get()->map(function (Employee $e) use ($rows, $date, $closed) {
                $a = $rows->get($e->id);

                return [
                    'id'        => $e->id,
                    'name'      => $e->name,
                    'position'  => $e->position,
                    'state'     => $a && $a->status !== 'absent' ? $a->state() : 'none',
                    'clock_in'  => $a?->clock_in_at?->format('H:i'),
                    'clock_out' => $a?->clock_out_at?->format('H:i'),
                    'shift'     => $e->shiftOn($date, $closed),
                ];
            }),
        ]);
    }

    public function clock(Request $request): JsonResponse
    {
        $this->device($request);
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'pin'         => ['required', 'string', 'max:6'],
            'action'      => ['required', 'in:in,out'],
            'photo'       => ['required', 'file', 'mimes:jpg,jpeg', 'max:2048'],
            'report'      => ['exclude_unless:action,out', 'required', 'string', 'min:3', 'max:' . self::REPORT_MAX],
        ], [
            'photo.*' => 'Selfie gagal diambil. Coba lagi.', 'pin.required' => 'Isi PIN dulu.',
            'report.required' => 'Ceritakan dulu hari ini, ada kendala atau tidak.', 'report.min' => 'Ceritanya terlalu pendek.',
            'report.max' => 'Ceritanya maksimal ' . self::REPORT_MAX . ' huruf.',
        ]);

        $employee = Employee::where('is_active', true)->findOrFail($data['employee_id']);
        $this->checkPin($employee, $data['pin']);

        $in   = $data['action'] === 'in';
        $date = Attendance::workday();
        $path = $request->file('photo')->store('attendance/' . substr($date, 0, 7), 'local');
        abort_unless($path, 500, 'Selfie gagal disimpan. Coba lagi.');

        try {
            $row = DB::transaction(function () use ($employee, $date, $in, $path, $data) {
                Employee::whereKey($employee->id)->lockForUpdate()->first(); // one tap at a time per person
                $row = Attendance::where('employee_id', $employee->id)->where('date', $date)->first();

                abort_if($row && in_array($row->status, ['izin', 'sakit'], true), 422, "Hari ini kamu tercatat {$row?->status}. Hubungi admin kalau ternyata masuk.");
                if ($in) {
                    abort_if($row?->clock_in_at !== null, 422, 'Kamu sudah absen masuk jam ' . $row?->clock_in_at?->format('H:i') . '.');
                    $shift = $employee->shiftOn($date);

                    return Attendance::updateOrCreate(['employee_id' => $employee->id, 'date' => $date], [
                        'status'          => 'present',
                        'clock_in_at'     => now(),
                        'clock_in_photo'  => $path,
                        'scheduled_start' => $shift['start'] ?? null,
                        'scheduled_end'   => $shift['end'] ?? null,
                        'late_minutes'    => Attendance::lateMinutes($date, $shift['start'] ?? null, now()),
                    ]);
                }

                abort_if($row?->clock_in_at === null, 422, 'Kamu belum absen masuk hari ini.');
                abort_if($row->clock_out_at !== null, 422, 'Kamu sudah absen pulang jam ' . $row->clock_out_at?->format('H:i') . '.');
                $row->update(['clock_out_at' => now(), 'clock_out_photo' => $path, 'report' => $data['report']]);

                return $row;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        if ($to = Booking::studioRecipients()) {
            Notification::route('mail', $to)->notify(new AttendanceAlert($row, $data['action']));
        }

        return response()->json([
            'action'         => $data['action'],
            'name'           => $employee->name,
            'time'           => ($in ? $row->clock_in_at : $row->clock_out_at)->format('H:i'),
            'late_minutes'   => $in ? $row->late_minutes : 0,
            'worked_minutes' => $in ? null : $row->workedMinutes(),
        ]);
    }

    private function device(Request $request): void
    {
        $device = AttendanceDevice::findByToken($request->header('X-Attendance-Device'));
        abort_unless($device !== null, 403, 'Perangkat ini belum didaftarkan untuk absen.');
        if (! $device->last_used_at || $device->last_used_at->lt(now()->subMinutes(5))) $device->update(['last_used_at' => now()]);
    }

    private function checkPin(Employee $employee, string $pin): void
    {
        $key = "attendance-pin:{$employee->id}";
        abort_if(
            RateLimiter::tooManyAttempts($key, self::PIN_TRIES), 429,
            'Terlalu banyak PIN salah. Coba lagi ' . max(1, (int) ceil(RateLimiter::availableIn($key) / 60)) . ' menit lagi.'
        );
        if (! Hash::check($pin, $employee->pin)) {
            RateLimiter::hit($key, self::PIN_LOCK_SECONDS);
            abort(422, 'PIN salah.');
        }
        RateLimiter::clear($key);
    }
}
