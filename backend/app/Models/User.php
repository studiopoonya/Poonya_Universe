<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role', 'phone', 'permissions'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'notifications_seen_at'];

    protected $appends = ['two_factor_enabled'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password'          => 'hashed',
            'permissions'       => 'array',
            'two_factor_secret'         => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at'   => 'datetime',
            'notifications_seen_at'     => 'datetime',
        ];
    }

    public function getTwoFactorEnabledAttribute(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** May open this admin page: admins all of them, staff only the ones ticked on their account. */
    public function canOpen(string $permission): bool
    {
        return $this->isAdmin() || ($this->role === 'staff' && in_array($permission, $this->permissions ?? [], true));
    }

    /** This person on the attendance list, if linked. */
    public function employee()
    {
        return $this->hasOne(Employee::class);
    }

    public function bookings()
    {
        return $this->hasMany(Booking::class);
    }
}
