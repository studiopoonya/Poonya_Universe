<?php

namespace Tests\Feature;

use App\Models\{ActivityLog, Attendance, ClosedDate, Employee};
use App\Notifications\AttendanceAlert;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Admin → Absen and the clock-in page on the studio tablet. */
class AttendanceTest extends TestCase
{
    private string $device;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->goTo('2027-01-04 08:00'); // a Monday
        $this->device = $this->asUser($this->admin())->postJson('/api/admin/attendance/devices', ['name' => 'Tablet depan'])->assertCreated()->json('token');
    }

    private function goTo(string $time): void
    {
        $this->travelTo(Carbon::parse($time));
    }

    /** Works Mon–Fri 10:00–18:00, PIN 1234. */
    private function employee(array $data = []): Employee
    {
        $id = $this->asUser($this->admin())->postJson('/api/admin/attendance/employees', $data + [
            'name' => 'Sari', 'pin' => '1234', 'is_active' => true,
            'schedule' => array_fill_keys(range(1, 5), ['start' => '10:00', 'end' => '18:00']),
        ])->assertCreated()->assertJsonMissingPath('pin')->json('id');

        return Employee::findOrFail($id);
    }

    private function clock(Employee $e, string $action, string $pin = '1234', ?string $device = null, ?string $report = 'Aman, tidak ada kendala.'): TestResponse
    {
        return $this->post('/api/attendance/clock',
            ['employee_id' => $e->id, 'pin' => $pin, 'action' => $action, 'photo' => UploadedFile::fake()->image('s.jpg', 480, 360)] + ($action === 'out' && $report !== null ? ['report' => $report] : []),
            ['X-Attendance-Device' => $device ?? $this->device, 'Accept' => 'application/json']);
    }

    private function record(Employee $e, array $data): TestResponse
    {
        return $this->asUser($this->admin())->putJson("/api/admin/attendance/employees/{$e->id}/record", $data);
    }

    public function test_clock_in_and_out_with_selfie(): void
    {
        $e = $this->employee();
        $this->goTo('2027-01-04 09:55');
        $this->clock($e, 'out')->assertStatus(422);
        $this->clock($e, 'in')->assertOk()->assertJson(['name' => 'Sari', 'time' => '09:55', 'late_minutes' => 0]);
        $this->clock($e, 'in')->assertStatus(422)->assertJsonFragment(['message' => 'Kamu sudah absen masuk jam 09:55.']);
        $this->goTo('2027-01-04 18:05');
        $this->clock($e, 'out')->assertOk()->assertJson(['time' => '18:05', 'worked_minutes' => 490]);
        $this->clock($e, 'out')->assertStatus(422);

        // Refused taps leave no photo behind
        $this->assertCount(2, Storage::disk('local')->allFiles('attendance'));

        $a = Attendance::sole();
        $this->asUser($this->admin())->get("/api/admin/attendance/records/{$a->id}/photo/in")->assertOk();
        $this->asUser($this->staff(['bookings']))->getJson("/api/admin/attendance/records/{$a->id}/photo/in")->assertForbidden();
    }

    public function test_clocking_in_well_before_the_shift_records_the_real_time(): void
    {
        $e = $this->employee();
        $this->goTo('2027-01-04 07:30');
        $this->clock($e, 'in')->assertOk()->assertJson(['time' => '07:30', 'late_minutes' => 0]);
        $this->asUser($this->admin())->getJson('/api/admin/attendance/day')->assertOk()
            ->assertJsonPath('employees.0.state', 'working')->assertJsonPath('employees.0.record.clock_in', '07:30')
            ->assertJsonPath('employees.0.record.photo_in', true);
    }

    public function test_coming_early_does_not_move_the_end_of_the_shift(): void
    {
        $e = $this->employee();
        $this->goTo('2027-01-04 07:30');
        $this->clock($e, 'in')->assertOk();
        $this->goTo('2027-01-04 17:30');
        $this->clock($e, 'out')->assertOk()->assertJson(['worked_minutes' => 600]); // counted from 07:30
        $this->asUser($this->admin())->getJson('/api/admin/attendance/day')->assertJsonPath('employees.0.record.early_minutes', 30);
        $this->getJson('/api/admin/attendance/recap?month=2027-01')->assertJsonPath('employees.0.early_count', 1);

        // A shift that ends after midnight
        $night = $this->employee(['name' => 'Malam', 'schedule' => [1 => ['start' => '17:00', 'end' => '01:00']]]);
        $row   = fn (string $out) => new Attendance(['date' => '2027-01-04', 'scheduled_start' => '17:00', 'scheduled_end' => '01:00', 'clock_out_at' => $out, 'employee_id' => $night->id]);
        $this->assertSame(60, $row('2027-01-05 00:00')->earlyLeaveMinutes());
        $this->assertSame(0, $row('2027-01-05 01:05')->earlyLeaveMinutes());
    }

    public function test_a_staff_account_is_linked_to_the_attendance_list(): void
    {
        $sari    = $this->employee();
        $admin   = $this->admin();
        $account = fn (string $name, array $attendance) => $this->asUser($admin)->postJson('/api/admin/accounts', [
            'name' => $name, 'email' => strtolower($name) . '@x.co', 'password' => 'rahasia123', 'role' => 'staff', 'permissions' => ['bookings'], 'attendance' => $attendance,
        ]);
        $hours = [1 => ['start' => '10:00', 'end' => '18:00']];
        $me    = fn (int $userId) => $this->asUser(\App\Models\User::find($userId))->getJson('/api/attendance/kiosk', ['X-Attendance-Device' => $this->device])->assertOk()->json('me');

        $account('Yodi', ['mode' => 'new', 'pin' => '12', 'schedule' => $hours])->assertJsonValidationErrors('attendance.pin');
        $this->assertDatabaseMissing('users', ['name' => 'Yodi']);
        $yodi = $account('Yodi', ['mode' => 'new', 'pin' => '5678', 'schedule' => $hours])->assertCreated()->json('id');
        $e    = Employee::where('user_id', $yodi)->sole();
        $this->assertSame(['name' => 'Yodi', 'employee_id' => $e->id], $me($yodi));
        $this->clock($e, 'in', '5678')->assertOk()->assertJson(['name' => 'Yodi']);

        // Already on the list: pick that name instead of adding a second one
        $account('Sari', ['mode' => 'new', 'pin' => '1111', 'schedule' => $hours])->assertStatus(422);
        $this->assertDatabaseMissing('users', ['name' => 'Sari']);
        $sariId = $account('Sari', ['mode' => 'existing', 'employee_id' => $sari->id])->assertCreated()->json('id');
        $this->assertSame($sari->id, $me($sariId)['employee_id']);
        $account('Lain', ['mode' => 'existing', 'employee_id' => $sari->id])->assertStatus(422);

        // Saving other details keeps the link; "tidak ikut absen" removes only the link
        $this->asUser($admin)->putJson("/api/admin/accounts/{$sariId}", ['name' => 'Sari B'])->assertOk();
        $this->assertSame($sariId, $sari->fresh()->user_id);
        $this->asUser($admin)->putJson("/api/admin/accounts/{$sariId}", ['attendance' => ['mode' => 'none']])->assertOk();
        $this->assertNull($me($sariId)['employee_id']);

        // Deleting the account keeps the attendance history; admins and guests have no "me"
        $this->asUser($admin)->deleteJson("/api/admin/accounts/{$yodi}")->assertOk();
        $this->assertNull($e->fresh()->user_id);
        $this->assertSame(1, $e->attendances()->count());
        $this->assertNull($me($admin->id));
    }

    public function test_only_a_registered_tablet_gets_in(): void
    {
        $e = $this->employee();
        $this->getJson('/api/attendance/kiosk')->assertForbidden();
        $this->clock($e, 'in', '1234', 'palsu')->assertForbidden();

        $this->getJson('/api/attendance/kiosk', ['X-Attendance-Device' => $this->device])->assertOk()
            ->assertJsonPath('employees.0.state', 'none')->assertJsonMissingPath('employees.0.pin');

        $id = $this->asUser($this->admin())->getJson('/api/admin/attendance/devices')->assertJsonMissingPath('0.token_hash')->json('0.id');
        $this->deleteJson("/api/admin/attendance/devices/{$id}")->assertOk();
        $this->getJson('/api/attendance/kiosk', ['X-Attendance-Device' => $this->device])->assertForbidden();
        $this->assertSame(0, Attendance::count());
    }

    public function test_the_tablet_does_not_use_up_customers_limits(): void
    {
        for ($i = 0; $i < 15; $i++) $this->getJson('/api/attendance/kiosk', ['X-Attendance-Device' => $this->device])->assertOk();
        $this->assertNotSame(429, $this->postJson('/api/bookings/lookup', ['order_id' => 'X', 'email' => 'a@example.com'])->status());
    }

    public function test_wrong_pin_locks_for_a_while(): void
    {
        $e = $this->employee();
        for ($i = 0; $i < 5; $i++) $this->clock($e, 'in', '0000')->assertStatus(422)->assertJsonFragment(['message' => 'PIN salah.']);
        $this->clock($e, 'in')->assertStatus(429);
        $this->travel(6)->minutes();
        $this->clock($e, 'in')->assertOk();
    }

    public function test_late_only_after_the_tolerance(): void
    {
        $a = $this->employee();
        $b = $this->employee(['name' => 'Budi']);
        $this->goTo('2027-01-04 10:10:40');
        $this->clock($a, 'in')->assertOk()->assertJson(['late_minutes' => 0]);
        $this->goTo('2027-01-04 10:11:00');
        $states = collect($this->asUser($this->admin())->getJson('/api/admin/attendance/day')->assertOk()->json('employees'))->pluck('state', 'name')->all();
        $this->assertSame(['Budi' => 'late_missing', 'Sari' => 'working'], $states);
        $this->clock($b, 'in')->assertOk()->assertJson(['late_minutes' => 11]);

        // Not a workday: never late
        $this->goTo('2027-01-09 13:00');
        $this->clock($a, 'in')->assertOk()->assertJson(['late_minutes' => 0]);
    }

    public function test_clocking_out_asks_how_the_day_went_and_the_studio_gets_an_email(): void
    {
        Notification::fake();
        $e = $this->employee();
        $this->goTo('2027-01-04 10:12');
        $this->clock($e, 'in')->assertOk();
        Notification::assertSentTo(new AnonymousNotifiable, AttendanceAlert::class, function (AttendanceAlert $n, array $channels, AnonymousNotifiable $to) {
            $mail = $n->toMail($to);
            $this->assertStringContainsString('Absen Masuk', $mail->subject);
            $this->assertStringContainsString('Telat 12 menit', implode(' ', array_map('strval', $mail->introLines)));
            $this->assertCount(1, $mail->rawAttachments); // the selfie
            return $to->routes['mail'] === \App\Models\User::where('role', 'admin')->pluck('email')->all(); // every admin, as nothing is set in Email
        });

        $this->goTo('2027-01-04 17:30');
        $this->clock($e, 'out', report: null)->assertStatus(422)->assertJsonFragment(['message' => 'Ceritakan dulu hari ini, ada kendala atau tidak.']);
        $this->clock($e, 'out', report: 'ok')->assertStatus(422);
        $this->assertNull(Attendance::sole()->clock_out_at);

        $this->clock($e, 'out', report: "Ramai.\n\nPrinter macet <b>sekali</b>.")->assertOk();
        $this->assertSame("Ramai.\n\nPrinter macet <b>sekali</b>.", Attendance::sole()->report);
        Notification::assertSentTimes(AttendanceAlert::class, 2);
        Notification::assertSentTo(new AnonymousNotifiable, AttendanceAlert::class, function (AttendanceAlert $n, array $c, AnonymousNotifiable $to) {
            $html = implode(' ', array_map('strval', $n->toMail($to)->introLines));
            if (! str_contains($html, 'Cerita hari ini')) return false;
            $this->assertStringContainsString('Printer macet &lt;b&gt;sekali&lt;/b&gt;', $html); // escaped
            $this->assertStringContainsString('Pulang cepat 30 menit', $html);
            return true;
        });

        $this->asUser($this->admin())->getJson('/api/admin/attendance/day?date=2027-01-04')->assertOk()
            ->assertJsonFragment(['report' => "Ramai.\n\nPrinter macet <b>sekali</b>."]);

        // Clocking in on a day off: no "on time" in the email
        $this->goTo('2027-01-09 11:00'); // Saturday
        $this->clock($e, 'in')->assertOk();
        Notification::assertSentTo(new AnonymousNotifiable, AttendanceAlert::class, fn (AttendanceAlert $n, array $c, AnonymousNotifiable $to) =>
            str_contains($html = implode(' ', array_map('strval', $n->toMail($to)->introLines)), 'Di luar jadwal kerja') && ! str_contains($html, 'Tepat waktu'));
    }

    public function test_clocking_out_after_midnight_belongs_to_the_evening_shift(): void
    {
        $e = $this->employee(['schedule' => [1 => ['start' => '16:00', 'end' => '00:30']]]);
        $this->goTo('2027-01-04 16:00');
        $this->clock($e, 'in')->assertOk();
        $this->goTo('2027-01-05 00:40');
        $this->clock($e, 'out')->assertOk()->assertJson(['worked_minutes' => 520]);
        $this->assertSame('2027-01-04', Attendance::sole()->date);

        // The same hours typed by hand
        $this->record($e, ['date' => '2027-01-04', 'status' => 'present', 'clock_in' => '16:00', 'clock_out' => '00:10'])->assertOk();
        $this->assertSame(490, Attendance::sole()->workedMinutes());
    }

    public function test_forgotten_clock_out_is_flagged_and_corrected_by_admin(): void
    {
        $e = $this->employee();
        $this->goTo('2027-01-04 10:30');
        $this->clock($e, 'in')->assertOk();
        $this->goTo('2027-01-05 09:00');
        $row = fn () => $this->asUser($this->admin())->getJson('/api/admin/attendance/day?date=2027-01-04')->json('employees.0');
        $this->assertSame('incomplete', $row()['state']);

        $this->record($e, ['date' => '2027-01-04', 'status' => 'present', 'clock_in' => '10:30', 'clock_out' => '18:00'])->assertOk();
        $this->assertSame('done', $row()['state']);
        $this->assertSame(30, $row()['record']['late_minutes']);
        $this->assertSame('Admin', $row()['record']['edited_by']);
        $this->assertTrue($row()['record']['photo_in']);
        $this->assertSame(1, ActivityLog::where('action', 'attendance.corrected')->count());

        $this->record($e, ['date' => '2027-01-05', 'status' => 'present', 'clock_in' => '10:00'])->assertStatus(422); // still to come
        $this->record($e, ['date' => '2027-01-05', 'status' => 'present'])->assertStatus(422);
        $this->asUser($this->staff(['bookings']))->putJson("/api/admin/attendance/employees/{$e->id}/record", ['date' => '2027-01-04', 'status' => 'sakit'])->assertForbidden();

        // Planned leave blocks clocking in
        $this->record($e, ['date' => '2027-01-06', 'status' => 'izin'])->assertOk();
        $this->goTo('2027-01-06 10:00');
        $this->clock($e, 'in')->assertStatus(422);
    }

    public function test_monthly_recap_counts_absences_but_not_days_off_or_closed_days(): void
    {
        $e = $this->employee();
        ClosedDate::create(['date' => '2027-01-06', 'reason' => 'Libur']);
        $this->record($e, ['date' => '2027-01-05', 'status' => 'sakit'])->assertOk();
        $this->goTo('2027-01-07 10:20');
        $this->clock($e, 'in')->assertOk();
        $this->goTo('2027-01-07 18:20');
        $this->clock($e, 'out')->assertOk();
        $this->goTo('2027-01-11 08:00'); // next Monday: 4 absent, 5 sick, 6 closed, 7 worked, 8 absent, 9-10 weekend

        $recap = fn () => $this->asUser($this->admin())->getJson('/api/admin/attendance/recap?month=2027-01')->assertOk()->json('employees.0');
        $want  = ['present' => 1, 'worked_minutes' => 480, 'late_count' => 1, 'late_minutes' => 20, 'izin' => 0, 'sakit' => 1, 'absent' => 2, 'incomplete' => 0];
        $this->assertSame($want, array_intersect_key($recap(), $want));

        // New hours from now on (Sundays only) don't change what already happened
        $this->asUser($this->admin())->putJson("/api/admin/attendance/employees/{$e->id}", ['name' => 'Sari', 'is_active' => true, 'schedule' => [7 => ['start' => '10:00', 'end' => '18:00']]])->assertOk();
        $this->assertSame($want, array_intersect_key($recap(), $want));
        $this->clock($e, 'in')->assertOk(); // PIN kept when left empty

        $csv = $this->asUser($this->admin())->get('/api/admin/attendance/recap/export?month=2027-01')->assertOk()->streamedContent();
        $this->assertStringContainsString('Sari;;2;8:00;1;20;0;0;1;2;0', $csv);
        $this->assertStringContainsString('2027-01-05;Sakit', $csv);

        $this->assertCount(11, $this->getJson("/api/admin/attendance/employees/{$e->id}/month?month=2027-01")->json('days'));
        $this->deleteJson("/api/admin/attendance/employees/{$e->id}")->assertStatus(422); // has history
    }

    public function test_someone_added_after_their_shift_started_is_not_late_that_day(): void
    {
        $this->goTo('2027-01-04 14:00');
        $this->clock($this->employee(), 'in')->assertOk()->assertJson(['late_minutes' => 0]);
    }

    public function test_deactivated_staff_leave_the_tablet_and_stop_counting(): void
    {
        $e   = $this->employee();
        $set = fn (bool $active) => $this->asUser($this->admin())->putJson("/api/admin/attendance/employees/{$e->id}", ['name' => 'Sari', 'is_active' => $active, 'schedule' => $e->schedule])->assertOk();
        $this->goTo('2027-01-06 08:00');
        $set(false);
        $this->clock($e, 'in')->assertNotFound();
        $this->goTo('2027-01-13 08:00');
        $set(true);
        $this->goTo('2027-01-14 08:00');
        // Absent on 4, 5 (before) and 13 (after); the week in between doesn't count
        $this->asUser($this->admin())->getJson('/api/admin/attendance/recap?month=2027-01')->assertJsonPath('employees.0.absent', 3);
    }

    public function test_old_selfies_are_deleted_but_the_hours_stay(): void
    {
        $this->clock($this->employee(), 'in')->assertOk();
        $this->travel(61)->days();
        Attendance::pruneOldPhotos();
        $this->assertSame([], Storage::disk('local')->allFiles('attendance'));
        $this->assertNull(Attendance::sole()->clock_in_photo);
        $this->assertNotNull(Attendance::sole()->clock_in_at);
    }

    public function test_pin_and_tolerance_rules(): void
    {
        $this->asUser($this->admin())->postJson('/api/admin/attendance/employees', ['name' => 'X', 'pin' => '12', 'is_active' => true, 'schedule' => []])
            ->assertStatus(422)->assertJsonFragment(['message' => 'PIN harus 4 sampai 6 angka.']);
        $this->putJson('/api/admin/attendance/tolerance', ['tolerance' => 0])->assertOk();
        $e = $this->employee();
        $this->assertNotSame('1234', $e->pin);
        $this->goTo('2027-01-04 10:01');
        $this->clock($e, 'in')->assertOk()->assertJson(['late_minutes' => 1]);
    }
}
