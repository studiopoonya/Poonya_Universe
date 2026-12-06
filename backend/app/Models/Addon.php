<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An extra sold with a booking: prints, an extra person, props… */
class Addon extends Model
{
    protected $fillable = ['name', 'description', 'price', 'max_qty', 'studio_type', 'adds_people', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return [
            'price'      => 'integer',
            'max_qty'    => 'integer',
            'adds_people' => 'boolean',
            'is_active'  => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('id');
    }
}
