<?php

namespace Tests\Concerns;

use App\Services\Alerts\AlertFile;

/** The alert file (ADR 0055) in a folder of this test's own, never storage/logs. */
trait UsesAlertFile
{
    protected string $alertFile;

    protected function useAlertFile(): void
    {
        $folder = sys_get_temp_dir().'/alerts-'.bin2hex(random_bytes(6));
        mkdir($folder);
        config(['alerts.file' => $this->alertFile = $folder.'/alerts.jsonl']);
        $this->beforeApplicationDestroyed(function () use ($folder) {
            @chmod($folder, 0755);
            array_map(unlink(...), glob($folder.'/*') ?: []);
            @rmdir($folder);
        });
    }

    /** @return list<array{at: int, kind: string, place: string, route: ?string}> */
    protected function alertLines(): array
    {
        return is_file($this->alertFile) ? iterator_to_array(AlertFile::lines($this->alertFile), false) : [];
    }
}
