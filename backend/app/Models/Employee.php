<?php

namespace App\Models;

use Carbon\{Carbon, CarbonPeriod};
use Illuminate\Database\Eloquent\Model;

class Employee extends Model
{
    protected $fillable = ['user_id', 'name', 'position', 'pin', 'schedule', 'active_from', 'is_active'];

    protected $hidden = ['pin'];

    public const PIN_RULE = 'regex:/^\d{4,6}$/';

    public const MESSAGES = ['pin.regex' => 'PIN harus 4 sampai 6 angka.', 'pin.required' => 'Isi PIN.', 'schedule.*' => 'Jam kerja belum lengkap.'];

    protected function casts(): array
    {
        return ['pin' => 'hashed', 'schedule' => 'array', 'is_active' => 'boolean'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Check and tidy working hours from a form. Keys 1 (Monday) to 7 (Sunday).
     *
     * @param  array<int|string, array{start: string, end: string}>  $days
     */
    public static function cleanSchedule(array $days): array
    {
        $schedule = [];
        foreach ($days as $day => $hours) {
            abort_unless(in_array((int) $day, range(1, 7), true), 422, 'Hari kerja tidak valid.');
            abort_if($hours['start'] === $hours['end'], 422, 'Jam masuk dan pulang tidak boleh sama.');
            $schedule[(int) $day] = ['start' => $hours['start'], 'end' => $hours['end']];
        }
        ksort($schedule);

        return $schedule;
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class);
    }

    /**
     * Working hours on a date, or null on a day off / closed day / before they started.
     *
     * @param  array<string>|null  $closed  closed dates already loaded (avoids a query per day)
     * @return array{start: string, end: string}|null
     */
    public function shiftOn(string $date, ?array $closed = null): ?array
    {
        if ($date < $this->active_from) return null;
        $closed ??= self::closedDates($date, $date);

        return in_array($date, $closed, true) ? null : ($this->schedule[(string) Carbon::parse($date)->dayOfWeekIso] ?? null);
    }

    /** First day that counts: today, or tomorrow when today's shift has already started. */
    public static function firstDay(array $schedule): string
    {
        $today = Attendance::workday();
        $shift = $schedule[(string) Carbon::parse($today)->dayOfWeekIso] ?? null;

        return $shift && now()->gt(Carbon::parse("$today {$shift['start']}")) ? Carbon::parse($today)->addDay()->toDateString() : $today;
    }

    /** @return array<string> */
    public static function closedDates(string $from, string $to): array
    {
        return ClosedDate::whereBetween('date', [$from, $to])->get()->map(fn ($c) => $c->date->toDateString())->all();
    }

    /** Write past absences down before the schedule changes, so the new one can't rewrite old months. */
    public function saveMissedDays(): void
    {
        $to = Carbon::parse(Attendance::workday())->subDay()->toDateString();
        if (! $this->is_active || $this->active_from > $to) return;

        $closed   = self::closedDates($this->active_from, $to);
        $recorded = $this->attendances()->pluck('date')->all();
        foreach (CarbonPeriod::create($this->active_from, $to) as $day) {
            $date = $day->toDateString();
            if (in_array($date, $recorded, true) || ! $shift = $this->shiftOn($date, $closed)) continue;
            $this->attendances()->create(['date' => $date, 'status' => 'absent', 'scheduled_start' => $shift['start'], 'scheduled_end' => $shift['end']]);
        }
    }
}
