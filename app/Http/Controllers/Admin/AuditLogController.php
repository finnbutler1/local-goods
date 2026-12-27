<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\AdminAuditEvent;
use App\Models\District;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Audit Log (ADR 0056), platform admin only: who did what, and when, newest
 * first. Reads only; there is no way to change or delete a line from here.
 */
class AuditLogController extends Controller
{
    private const PER_PAGE = 50;

    public function __invoke(Request $request): View
    {
        Gate::authorize('see-audit-log');
        $day = ['nullable', 'date_format:Y-m-d'];
        $filters = $request->validate([
            'person' => ['nullable', 'integer', 'min:1'],
            'kind' => ['nullable', Rule::in(array_keys(AuditAction::GROUPS))],
            'from' => $day, 'to' => $day,
        ], ['from.date_format' => 'Enter the first day as a date.', 'to.date_format' => 'Enter the last day as a date.']);
        $at = fn (string $date) => CarbonImmutable::createFromFormat('!Y-m-d', $date, config('fraud.timezone'));

        $lines = AdminAuditEvent::with('actor')
            // What they did, and what was done to their account.
            ->when($filters['person'] ?? null, fn ($q, $id) => $q->where(fn ($q) => $q->where('actor_user_id', $id)
                ->orWhere(fn ($q) => $q->where('subject_type', 'user')->where('subject_id', $id))))
            ->when($filters['kind'] ?? null, fn ($q, $kind) => $q->whereIn('action', array_values(array_filter(AuditAction::cases(), fn ($a) => $a->group() === $kind))))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('occurred_at', '>=', $at($d)->utc()))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('occurred_at', '<', $at($d)->addDay()->utc()))
            ->orderByDesc('id')->simplePaginate(self::PER_PAGE)->withQueryString();

        $ids = AdminAuditEvent::whereNotNull('actor_user_id')->distinct()->orderBy('actor_user_id')->pluck('actor_user_id');

        return view('admin.audit-log', [
            'lines' => $lines, 'filters' => $filters, 'people' => $ids, 'users' => User::whereIn('id', $ids)->get(['id', 'name'])->keyBy('id'),
            'districts' => District::pluck('name', 'id'),
        ]);
    }
}
