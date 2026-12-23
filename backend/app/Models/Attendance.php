<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** One employee on one workday: hours worked, leave, or absent. */
class Attendance extends Model
{
    /** A workday runs until 04:00, so clocking out after midnight still belongs to the evening shift. */
    public const DAY_STARTS_HOUR = 4;

    public const DEFAULT_TOLERANCE = 10;

    /** Selfies are only for checking recent days. */
    public const KEEP_PHOTOS_DAYS = 60;

    protected $fillable = [
        'employee_id', 'date', 'status', 'clock_in_at', 'clock_out_at', 'clock_in_photo', 'clock_out_photo',
        'scheduled_start', 'scheduled_end', 'late_minutes', 'note', 'report', 'edited_by',
    ];

    protected function casts(): array
    {
        return ['clock_in_at' => 'datetime', 'clock_out_at' => 'datetime', 'late_minutes' => 'integer'];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public static function workday(): string
    {
        return now()->subHours(self::DAY_STARTS_HOUR)->toDateString();
    }

    public static function tolerance(): int
    {
        return (int) Setting::get('attendance_tolerance', self::DEFAULT_TOLERANCE);
    }

    /** Full minutes late, or 0 while still within the tolerance. */
    public static function lateMinutes(string $date, ?string $scheduledStart, ?Carbon $clockIn): int
    {
        if (! $scheduledStart || ! $clockIn) return 0;
        $late = (int) floor(Carbon::parse("$date $scheduledStart")->diffInMinutes($clockIn, false));

        return $late > self::tolerance() ? $late : 0;
    }

    /** Minutes clocked out before the shift ended. Coming in early doesn't move the end. */
    public function earlyLeaveMinutes(): int
    {
        if (! $this->clock_out_at || ! $this->scheduled_start || ! $this->scheduled_end) return 0;
        $end = Carbon::parse("{$this->date} {$this->scheduled_end}");
        if ($this->scheduled_end <= $this->scheduled_start) $end->addDay(); // shift ends after midnight

        return max(0, (int) ceil($this->clock_out_at->diffInMinutes($end, false)));
    }

    public function workedMinutes(): ?int
    {
        return $this->clock_in_at && $this->clock_out_at ? (int) floor($this->clock_in_at->diffInMinutes($this->clock_out_at)) : null;
    }

    /** working / done / incomplete (forgot to clock out), or the leave / absent status. */
    public function state(): string
    {
        return match (true) {
            $this->status !== 'present'    => $this->status,
            $this->clock_out_at !== null   => 'done',
            $this->date >= self::workday() => 'working',
            default                        => 'incomplete',
        };
    }

    /** What the admin pages show. */
    public function toRow(): array
    {
        return [
            'id'             => $this->id,
            'clock_in'       => $this->clock_in_at?->format('H:i'),
            'clock_out'      => $this->clock_out_at?->format('H:i'),
            'photo_in'       => $this->clock_in_photo !== null,
            'photo_out'      => $this->clock_out_photo !== null,
            'late_minutes'   => $this->late_minutes,
            'early_minutes'  => $this->earlyLeaveMinutes(),
            'worked_minutes' => $this->workedMinutes(),
            'note'           => $this->note,
            'report'         => $this->report,
            'edited_by'      => $this->edited_by,
        ];
    }

    public static function pruneOldPhotos(): void
    {
        static::where('date', '<', today()->subDays(self::KEEP_PHOTOS_DAYS)->toDateString())
            ->where(fn ($q) => $q->whereNotNull('clock_in_photo')->orWhereNotNull('clock_out_photo'))
            ->eachById(function (self $a) {
                Storage::disk('local')->delete(array_filter([$a->clock_in_photo, $a->clock_out_photo]));
                $a->update(['clock_in_photo' => null, 'clock_out_photo' => null]);
            });
    }
}
