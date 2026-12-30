<?php

namespace App\Models;

use App\Services\EmployeeGroups;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * People at one employer with their own monthly amount (ADR 0061). Only
 * EmployeeGroups writes one. In the app, only HR reads the name: no report, file, email,
 * audit line or AI does (GroupsStayPrivateTest).
 */
#[Hidden(['name'])]
class EmployeeGroup extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['monthly_cents' => 'integer', 'archived_at' => 'datetime'];
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class);
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
