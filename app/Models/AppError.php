<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Errors of one kind, in one place, counted per five minutes (ADR 0055). Never an error's message. */
class AppError extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['period_start' => 'datetime'];
    }
}
