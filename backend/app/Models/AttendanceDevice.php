<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A tablet allowed to open the clock-in page. Only a hash of its token is kept. */
class AttendanceDevice extends Model
{
    protected $fillable = ['name', 'token_hash', 'last_used_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime'];
    }

    public static function findByToken(?string $token): ?self
    {
        return $token ? static::where('token_hash', hash('sha256', $token))->first() : null;
    }
}
