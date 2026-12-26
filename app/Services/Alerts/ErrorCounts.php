<?php

namespace App\Services\Alerts;

use App\Models\AppError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Saves what requests wrote to the local file (AlertFile) as counts per five minutes (ADR 0055). */
class ErrorCounts
{
    public const PERIOD_SECONDS = 300;

    public function save(): int
    {
        $path = AlertFile::take();
        if ($path === null) {
            return 0;
        }

        $counts = [];
        $lines = 0;
        foreach (AlertFile::lines($path) as $line) {
            $period = $line['at'] - $line['at'] % self::PERIOD_SECONDS;
            $print = hash('sha256', implode("\n", [$line['kind'], $line['place'], (string) $line['route']]));
            $counts[$print.$period] ??= ['fingerprint' => $print, 'period_start' => CarbonImmutable::createFromTimestampUTC($period)->format('Y-m-d H:i:s'),
                'kind' => $line['kind'], 'place' => $line['place'], 'route' => $line['route'], 'count' => 0];
            $counts[$print.$period]['count']++;
            $lines++;
        }

        // All or nothing, then the file goes. Stopped in between, the same lines are counted a second time: better than losing them.
        DB::transaction(function () use ($counts) {
            foreach ($counts as $row) {
                AppError::insertOrIgnore([['count' => 0, 'created_at' => now(), 'updated_at' => now()] + $row]);
                AppError::where('fingerprint', $row['fingerprint'])->where('period_start', $row['period_start'])->increment('count', $row['count']);
            }
        });
        @unlink($path);

        return $lines;
    }
}
