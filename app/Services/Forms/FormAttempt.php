<?php

namespace App\Services\Forms;

use App\Models\FormSubmission;

/** One go at doing what a form asked for (ADR 0052). A later go replaces it once it looks dead. */
final readonly class FormAttempt
{
    public function __construct(private int $id, private int $number) {}

    /**
     * Call this inside the transaction that saves the record, so the record
     * and "done" are saved together or not at all. If this attempt was given
     * up on meanwhile, it throws and that transaction saves nothing.
     *
     * The row is locked here, last: every other lock (employer, employee,
     * purchases) comes first, in each attempt alike, so they can't cross.
     *
     * @param  array<string, int|list<int>>  $result  record ids only
     */
    public function finish(array $result): void
    {
        $mine = FormSubmission::whereKey($this->id)->where('status', FormSubmission::WORKING)->where('attempt', $this->number)
            ->update(['status' => FormSubmission::DONE, 'result' => json_encode($result)]);
        if ($mine !== 1) {
            throw new FormAttemptReplaced;
        }
    }

    /** Nothing was saved: the same form can be sent again, also with other details. Never touches a finished or newer attempt. */
    public function release(): void
    {
        FormSubmission::whereKey($this->id)->where('status', FormSubmission::WORKING)->where('attempt', $this->number)->delete();
    }
}
