<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Employee, User};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\DB;

class AccountController extends Controller
{
    private function requireAdmin(Request $request): void
    {
        abort_if($request->user()->role !== 'admin', 403, 'Hanya admin yang dapat mengelola akun.');
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        return response()->json(
            User::with('employee:id,user_id,name')->whereIn('role', ['admin', 'staff'])
                ->orderByRaw("role = 'admin' DESC")
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role', 'permissions', 'two_factor_confirmed_at', 'created_at'])
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate([
            'name'          => ['required', 'string', 'max:100'],
            'email'         => ['required', 'email', 'unique:users,email'],
            'password'      => ['required', 'string', 'min:8'],
            'role'          => ['required', 'in:admin,staff'],
            'permissions'   => ['nullable', 'array'],
            'permissions.*' => ['string'],
        ]);
        $attendance = $this->validateAttendance($request);
        $data['password'] = bcrypt($data['password']);
        if ($data['role'] === 'admin') $data['permissions'] = null;

        $user = DB::transaction(function () use ($data, $attendance) {
            $user = User::create($data);
            $this->linkAttendance($user, $attendance);

            return $user;
        });
        \App\Services\Activity::log('account.created', "Akun {$user->role} {$user->name} ({$user->email}) dibuat", $user);

        return response()->json($user, 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate([
            'name'          => ['sometimes', 'required', 'string', 'max:100'],
            'email'         => ['sometimes', 'required', 'email', 'unique:users,email,' . $user->id],
            'password'      => ['nullable', 'string', 'min:8'],
            'role'          => ['sometimes', 'required', 'in:admin,staff'],
            'permissions'   => ['nullable', 'array'],
            'permissions.*' => ['string'],
        ]);

        $attendance = $this->validateAttendance($request);

        abort_if(
            $user->role === 'admin' && ($data['role'] ?? 'admin') !== 'admin'
                && User::where('role', 'admin')->count() <= 1,
            422,
            'Minimal harus ada 1 admin aktif.'
        );

        if (!empty($data['password'])) {
            $data['password'] = bcrypt($data['password']);
        } else {
            unset($data['password']);
        }

        if (($data['role'] ?? $user->role) === 'admin') $data['permissions'] = null;

        DB::transaction(function () use ($user, $data, $attendance) {
            $user->update($data);
            $this->linkAttendance($user, $attendance);
        });
        \App\Services\Activity::log('account.updated', "Akun {$user->name} diubah", $user, array_merge(array_keys(array_diff_key($user->getChanges(), ['updated_at' => 1, 'password' => 1])), isset($data['password']) ? ['password diganti'] : []));

        return response()->json($user->fresh());
    }

    /** "Absen" in the account form: nothing sent = leave as it is. */
    private function validateAttendance(Request $request): ?array
    {
        if (! $request->has('attendance')) return null;

        $messages = collect(Employee::MESSAGES)->mapWithKeys(fn ($m, $k) => ["attendance.$k" => $m])->all();

        return $request->validate([
            'attendance.mode'             => ['required', 'in:none,new,existing'],
            'attendance.employee_id'      => ['exclude_unless:attendance.mode,existing', 'required', 'integer', 'exists:employees,id'],
            'attendance.pin'              => ['exclude_unless:attendance.mode,new', 'required', 'string', Employee::PIN_RULE],
            'attendance.schedule'         => ['exclude_unless:attendance.mode,new', 'present', 'array'],
            'attendance.schedule.*.start' => ['exclude_unless:attendance.mode,new', 'required', 'date_format:H:i'],
            'attendance.schedule.*.end'   => ['exclude_unless:attendance.mode,new', 'required', 'date_format:H:i'],
        ], $messages)['attendance'];
    }

    /** Connect a staff account to a person on the attendance list, so the clock-in page knows who is signed in. */
    private function linkAttendance(User $user, ?array $a): void
    {
        if (! $a || $user->role !== 'staff') return;

        if ($a['mode'] === 'existing') {
            $employee = Employee::lockForUpdate()->findOrFail($a['employee_id']);
            abort_if($employee->user_id && $employee->user_id !== $user->id, 422, "{$employee->name} sudah tersambung ke akun lain.");
        }
        if ($a['mode'] === 'new') {
            abort_if(
                Employee::where('name', $user->name)->whereNull('user_id')->exists(), 422,
                "{$user->name} sudah ada di daftar absen. Pilih namanya di kolom Absen."
            );
            $schedule = Employee::cleanSchedule($a['schedule']);
            $employee = new Employee(['name' => $user->name, 'pin' => $a['pin'], 'schedule' => $schedule, 'active_from' => Employee::firstDay($schedule), 'is_active' => true]);
        }

        Employee::where('user_id', $user->id)->when($employee->id ?? null, fn ($q, $id) => $q->whereKeyNot($id))->update(['user_id' => null]);
        if (isset($employee)) $employee->fill(['user_id' => $user->id])->save();
    }

    /** For a staff member who lost their phone: turn their 2FA off so they can log in and set it up again. */
    public function resetTwoFactor(Request $request, User $user): JsonResponse
    {
        $this->requireAdmin($request);

        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
        $user->tokens()->delete(); // sign them out everywhere
        \App\Services\Activity::log('account.2fa_reset', "Verifikasi 2 langkah {$user->name} direset", $user);

        return response()->json(['message' => "Verifikasi 2 langkah {$user->name} direset."]);
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        $this->requireAdmin($request);
        abort_if($user->id === $request->user()->id, 422, 'Tidak dapat menghapus akun sendiri.');
        abort_if(
            $user->role === 'admin' && User::where('role', 'admin')->count() <= 1,
            422,
            'Minimal harus ada 1 admin aktif.'
        );
        $user->delete();
        \App\Services\Activity::log('account.deleted', "Akun {$user->name} ({$user->email}) dihapus");

        return response()->json(['message' => 'Akun dihapus.']);
    }
}
