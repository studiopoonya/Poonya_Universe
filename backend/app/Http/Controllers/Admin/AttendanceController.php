<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Attendance, AttendanceDevice, Employee, Setting};
use App\Services\Activity;
use App\Support\Csv;
use Carbon\{Carbon, CarbonPeriod};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\{Collection, Str};
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Admin → Absen: who is in today, corrections, monthly recap, and the tablets that may clock people in. */
class AttendanceController extends Controller
{
    private const STATE_LABEL = [
        'done' => 'Hadir', 'working' => 'Sedang kerja', 'incomplete' => 'Belum absen pulang', 'izin' => 'Izin', 'sakit' => 'Sakit',
        'absent' => 'Tidak hadir', 'late_missing' => 'Belum datang', 'waiting' => 'Belum absen', 'off' => 'Libur',
    ];

    /** Everyone on one day. */
    public function day(Request $request): JsonResponse
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $today  = Attendance::workday();
        $date   = $request->date ?? $today;
        $closed = Employee::closedDates($date, $date);
        $rows   = Attendance::where('date', $date)->get()->keyBy('employee_id');

        return response()->json([
            'date'      => $date,
            'today'     => $today,
            'closed'    => $closed !== [],
            'employees' => Employee::orderBy('name')->get()
                ->filter(fn (Employee $e) => $e->is_active || $rows->has($e->id))
                ->map(fn (Employee $e) => ['id' => $e->id, 'name' => $e->name, 'position' => $e->position] + $this->dayRow($e, $date, $rows->get($e->id), $closed))
                ->values(),
        ]);
    }

    /** Totals per employee for a month. */
    public function recap(Request $request): JsonResponse
    {
        [$from, $to] = $this->month($request);

        return response()->json([
            'month'     => substr($from, 0, 7),
            'employees' => $this->recapRows($from, $to)->map(fn ($r) => collect($r)->except('days')),
        ]);
    }

    /** One employee's month, day by day. */
    public function employeeMonth(Request $request, Employee $employee): JsonResponse
    {
        [$from, $to] = $this->month($request);
        $records = $employee->attendances()->whereBetween('date', [$from, $to])->get();

        return response()->json(['days' => $this->monthDays($employee, $from, $to, Employee::closedDates($from, $to), $records)]);
    }

    public function export(Request $request): StreamedResponse
    {
        [$from, $to] = $this->month($request);
        $rows  = $this->recapRows($from, $to);
        $hours = fn (?int $m) => $m === null ? '' : sprintf('%d:%02d', intdiv($m, 60), $m % 60);

        return response()->streamDownload(function () use ($rows, $hours) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows names correctly
            fputcsv($out, ['Nama', 'Jabatan', 'Hari Masuk', 'Total Jam Kerja', 'Kali Telat', 'Total Telat (menit)', 'Kali Pulang Cepat', 'Izin', 'Sakit', 'Tidak Hadir', 'Belum Absen Pulang'], ';');
            foreach ($rows as $r) {
                fputcsv($out, [Csv::text($r['name']), Csv::text($r['position']), $r['present'], $hours($r['worked_minutes']), $r['late_count'], $r['late_minutes'], $r['early_count'],
                    $r['izin'], $r['sakit'], $r['absent'], $r['incomplete']], ';');
            }
            fwrite($out, "\n");
            fputcsv($out, ['Nama', 'Tanggal', 'Status', 'Jadwal', 'Masuk', 'Pulang', 'Jam Kerja', 'Telat (menit)', 'Pulang Cepat (menit)', 'Catatan', 'Dikoreksi Oleh'], ';');
            foreach ($rows as $r) {
                foreach ($r['days'] as $d) {
                    if ($d['state'] === 'off') continue;
                    $a = $d['record'];
                    fputcsv($out, [Csv::text($r['name']), $d['date'], self::STATE_LABEL[$d['state']], $d['shift'] ? "{$d['shift']['start']} - {$d['shift']['end']}" : '',
                        $a['clock_in'] ?? '', $a['clock_out'] ?? '', $hours($a['worked_minutes'] ?? null), $a['late_minutes'] ?? 0, $a['early_minutes'] ?? 0, Csv::text($a['note'] ?? ''), Csv::text($a['edited_by'] ?? '')], ';');
                }
            }
            fclose($out);
        }, 'absen-' . substr($from, 0, 7) . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Fill in or correct one day by hand (forgot to clock out, sick, the tablet was broken). */
    public function saveRecord(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate([
            'date'      => ['required', 'date_format:Y-m-d'],
            'status'    => ['required', 'in:present,izin,sakit,absent'],
            'clock_in'  => ['nullable', 'required_if:status,present', 'date_format:H:i'],
            'clock_out' => ['nullable', 'date_format:H:i'],
            'note'      => ['nullable', 'string', 'max:255'],
        ], ['clock_in.required_if' => 'Isi jam masuk.']);

        $date    = $data['date'];
        $present = $data['status'] === 'present';
        // Leave can be noted ahead; hours and absences can't
        abort_if(! in_array($data['status'], ['izin', 'sakit'], true) && $date > Attendance::workday(), 422, 'Tanggal ini belum lewat.');

        $in  = $present ? $this->at($date, $data['clock_in']) : null;
        $out = $present && ! empty($data['clock_out']) ? $this->at($date, $data['clock_out']) : null;
        if ($out && $out->lte($in)) $out->addDay(); // ended after midnight
        abort_if($in?->isFuture() || $out?->isFuture(), 422, 'Jam yang diisi belum lewat. Cek lagi jam masuk dan pulangnya.');

        $row = Attendance::firstOrNew(['employee_id' => $employee->id, 'date' => $date]);
        // A time left unchanged keeps the exact second that was recorded
        if ($in && $row->clock_in_at?->format('Y-m-d H:i') === $in->format('Y-m-d H:i')) $in = $row->clock_in_at;
        if ($out && $row->clock_out_at?->format('Y-m-d H:i') === $out->format('Y-m-d H:i')) $out = $row->clock_out_at;
        $shift = $row->exists ? ['start' => $row->scheduled_start, 'end' => $row->scheduled_end] : $employee->shiftOn($date);

        $row->fill([
            'status'          => $data['status'],
            'clock_in_at'     => $in,
            'clock_out_at'    => $out,
            'scheduled_start' => $shift['start'] ?? null,
            'scheduled_end'   => $shift['end'] ?? null,
            'late_minutes'    => Attendance::lateMinutes($date, $shift['start'] ?? null, $in),
            'note'            => $data['note'] ?? null,
            'edited_by'       => $request->user()->name,
        ])->save();

        $what = $present ? "masuk {$data['clock_in']}, pulang " . ($data['clock_out'] ?? '-') : self::STATE_LABEL[$data['status']];
        Activity::log('attendance.corrected', "Absen {$employee->name} tanggal " . Carbon::parse($date)->format('d/m/Y') . " dikoreksi: {$what}", $row);

        return response()->json(['message' => 'Absen disimpan.']);
    }

    /** Selfies are private: only served to a signed-in admin. */
    public function photo(Attendance $attendance, string $which)
    {
        $path = $which === 'in' ? $attendance->clock_in_photo : $attendance->clock_out_photo;
        abort_unless($path && Storage::disk('local')->exists($path), 404, 'Foto tidak ada.');

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store']);
    }

    // ── Staff ──────────────────────────────────────────────────────────────

    public function employees(): JsonResponse
    {
        return response()->json(['tolerance' => Attendance::tolerance(), 'employees' => Employee::orderByDesc('is_active')->orderBy('name')->get()]);
    }

    public function storeEmployee(Request $request): JsonResponse
    {
        $data     = $this->validateEmployee($request);
        $employee = Employee::create($data + ['active_from' => Employee::firstDay($data['schedule'])]);
        Activity::log('attendance.employee_created', "Staff absen {$employee->name} ditambahkan", $employee);

        return response()->json($employee, 201);
    }

    public function updateEmployee(Request $request, Employee $employee): JsonResponse
    {
        $data = $this->validateEmployee($request, $employee);
        if (empty($data['pin'])) unset($data['pin']);

        if ($employee->schedule != $data['schedule'] || ! $data['is_active']) {
            // Past days are settled first; the new hours only count from today
            $employee->saveMissedDays();
            $data['active_from'] = max($employee->active_from, Attendance::workday());
        }
        if (! $employee->is_active && $data['is_active']) $data['active_from'] = Employee::firstDay($data['schedule']);

        $employee->update($data);
        Activity::log('attendance.employee_updated', "Staff absen {$employee->name} diubah" . (isset($data['pin']) ? ' (PIN diganti)' : ''), $employee);

        return response()->json($employee);
    }

    public function destroyEmployee(Employee $employee): JsonResponse
    {
        abort_if($employee->attendances()->exists(), 422, "{$employee->name} sudah punya riwayat absen. Nonaktifkan saja supaya rekapnya tetap ada.");
        $employee->delete();
        Activity::log('attendance.employee_deleted', "Staff absen {$employee->name} dihapus");

        return response()->json(['message' => 'Staff dihapus.']);
    }

    public function updateTolerance(Request $request): JsonResponse
    {
        $data = $request->validate(['tolerance' => ['required', 'integer', 'between:0,120']]);
        Setting::set('attendance_tolerance', (string) $data['tolerance']);
        Activity::log('attendance.tolerance', "Toleransi telat diubah ke {$data['tolerance']} menit");

        return response()->json(['message' => 'Toleransi disimpan. Berlaku untuk absen berikutnya.']);
    }

    // ── Tablets ────────────────────────────────────────────────────────────

    public function devices(): JsonResponse
    {
        return response()->json(AttendanceDevice::orderBy('name')->get());
    }

    /** The token is only given once, to the tablet that asked for it. */
    public function storeDevice(Request $request): JsonResponse
    {
        $data   = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $token  = Str::random(48);
        $device = AttendanceDevice::create(['name' => $data['name'], 'token_hash' => hash('sha256', $token)]);
        Activity::log('attendance.device_added', "Tablet absen \"{$device->name}\" didaftarkan", $device);

        return response()->json(['id' => $device->id, 'token' => $token], 201);
    }

    public function destroyDevice(AttendanceDevice $device): JsonResponse
    {
        $device->delete();
        Activity::log('attendance.device_removed', "Tablet absen \"{$device->name}\" dihapus");

        return response()->json(['message' => 'Tablet dihapus. Halaman absen di tablet itu tidak bisa dipakai lagi.']);
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    private function validateEmployee(Request $request, ?Employee $employee = null): array
    {
        $data = $request->validate([
            'name'             => ['required', 'string', 'max:100'],
            'position'         => ['nullable', 'string', 'max:100'],
            'pin'              => [$employee ? 'nullable' : 'required', 'string', 'regex:/^\d{4,6}$/'],
            'is_active'        => ['required', 'boolean'],
            'schedule'         => ['present', 'array'],
            'schedule.*.start' => ['required', 'date_format:H:i'],
            'schedule.*.end'   => ['required', 'date_format:H:i'],
        ], ['pin.regex' => 'PIN harus 4 sampai 6 angka.', 'pin.required' => 'Isi PIN.', 'schedule.*' => 'Jam kerja belum lengkap.']);

        $schedule = [];
        foreach ($data['schedule'] as $day => $hours) {
            abort_unless(in_array((int) $day, range(1, 7), true), 422, 'Hari kerja tidak valid.');
            abort_if($hours['start'] === $hours['end'], 422, 'Jam masuk dan pulang tidak boleh sama.');
            $schedule[(int) $day] = ['start' => $hours['start'], 'end' => $hours['end']];
        }
        ksort($schedule);
        $data['schedule'] = $schedule;

        return $data;
    }

    /** A clock time on a workday; before 04:00 means after midnight. */
    private function at(string $date, string $time): Carbon
    {
        $at = Carbon::parse("$date $time");

        return $at->hour < Attendance::DAY_STARTS_HOUR ? $at->addDay() : $at;
    }

    /** @return array{0: string, 1: string} */
    private function month(Request $request): array
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $start = Carbon::parse(($request->month ?? substr(Attendance::workday(), 0, 7)) . '-01');

        return [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()];
    }

    /** @return array{state: string, shift: ?array, record: ?array} */
    private function dayRow(Employee $e, string $date, ?Attendance $a, array $closed): array
    {
        $shift = match (true) {
            $a === null                  => $e->shiftOn($date, $closed),
            $a->scheduled_start !== null => ['start' => $a->scheduled_start, 'end' => $a->scheduled_end],
            default                      => null,
        };
        $today = Attendance::workday();

        $state = match (true) {
            $a !== null                         => $a->state(),
            ! $e->is_active || $shift === null  => 'off',
            $date < $today                      => 'absent',
            $date > $today                      => 'waiting',
            default                             => now()->gte(Carbon::parse("$date {$shift['start']}")->addMinutes(Attendance::tolerance() + 1)) ? 'late_missing' : 'waiting',
        };

        return ['state' => $state, 'shift' => $shift, 'record' => $a?->toRow()];
    }

    private function monthDays(Employee $e, string $from, string $to, array $closed, Collection $records): array
    {
        $byDate = $records->keyBy('date');
        $last   = min($to, max(Attendance::workday(), (string) $records->max('date'))); // planned leave may lie ahead
        if ($from > $last) return [];

        return collect(CarbonPeriod::create($from, $last))
            ->map(fn ($d) => ['date' => $d->toDateString()] + $this->dayRow($e, $d->toDateString(), $byDate->get($d->toDateString()), $closed))
            ->values()->all();
    }

    private function recapRows(string $from, string $to): Collection
    {
        $closed  = Employee::closedDates($from, $to);
        $records = Attendance::whereBetween('date', [$from, $to])->get()->groupBy('employee_id');

        return Employee::orderBy('name')->get()
            ->filter(fn (Employee $e) => $e->is_active || $records->has($e->id))
            ->map(function (Employee $e) use ($from, $to, $closed, $records) {
                $mine   = $records->get($e->id, collect());
                $days   = $this->monthDays($e, $from, $to, $closed, $mine);
                $states = array_count_values(array_column($days, 'state'));
                $late   = $mine->where('late_minutes', '>', 0);

                return [
                    'id' => $e->id, 'name' => $e->name, 'position' => $e->position, 'is_active' => $e->is_active,
                    'present'        => $mine->where('status', 'present')->count(),
                    'worked_minutes' => (int) $mine->sum(fn (Attendance $a) => $a->workedMinutes() ?? 0),
                    'late_count'     => $late->count(),
                    'late_minutes'   => (int) $late->sum('late_minutes'),
                    'early_count'    => $mine->filter(fn (Attendance $a) => $a->earlyLeaveMinutes() > 0)->count(),
                    'izin'           => $states['izin'] ?? 0,
                    'sakit'          => $states['sakit'] ?? 0,
                    'absent'         => $states['absent'] ?? 0,
                    'incomplete'     => $states['incomplete'] ?? 0,
                    'days'           => $days,
                ];
            })->values();
    }
}
