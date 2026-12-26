<?php

namespace App\Services\Alerts;

/** The app server's own disk, memory and uptime (ADR 0055), read from the server itself. Null = can't tell (a computer that isn't Linux). */
class ServerHealth
{
    public function diskPercent(): ?int
    {
        $total = @disk_total_space(storage_path());
        $free = @disk_free_space(storage_path());

        return $total && $free !== false ? (int) round(100 * (1 - $free / $total)) : null;
    }

    public function memoryPercent(): ?int
    {
        return self::memoryIn((string) @file_get_contents('/proc/meminfo'));
    }

    /** Seconds since the server started. */
    public function uptimeSeconds(): ?int
    {
        $text = (string) @file_get_contents('/proc/uptime');

        return preg_match('/^(\d+)/', $text, $m) === 1 ? (int) $m[1] : null;
    }

    /** MemAvailable counts memory Linux can give back at once, so a busy file cache is no alarm. */
    public static function memoryIn(string $meminfo): ?int
    {
        return preg_match('/^MemTotal:\s+(\d+)/m', $meminfo, $total) === 1 && preg_match('/^MemAvailable:\s+(\d+)/m', $meminfo, $free) === 1 && (int) $total[1] > 0
            ? (int) round(100 * (1 - (int) $free[1] / (int) $total[1])) : null;
    }
}
