<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Poste extends Model
{
    public const SLUG_AUTRE = 'autre';

    protected $fillable = ['nom', 'slug', 'role'];

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function estAutre(): bool
    {
        return $this->slug === self::SLUG_AUTRE;
    }
}
