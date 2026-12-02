<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['level', 'action', 'description', 'user_id', 'actor', 'subject_type', 'subject_id', 'properties', 'ip'];

    protected function casts(): array
    {
        return ['properties' => 'array', 'created_at' => 'datetime'];
    }

    public function subject()
    {
        return $this->morphTo();
    }
}
