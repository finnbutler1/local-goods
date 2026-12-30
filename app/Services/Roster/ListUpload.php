<?php

namespace App\Services\Roster;

use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\EmployeeGroups;
use App\Services\Invitations\Invitations;
use App\Services\Invitations\RosterRows;
use App\Support\PlainEmail;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Adding many people at once from a file (ADR 0061). Checking saves nothing:
 * the rows that passed go back to the browser, encrypted, and only they can be
 * confirmed, by the same person, for the same employer, within 30 minutes.
 * Confirming checks everything again and adds every ticked row, or nobody.
 *
 * An address is compared only with what this employer typed before (its own
 * invites and lists), never with accounts: HR must not learn whether an
 * address has one, or that someone moved their sign-in.
 */
class ListUpload
{
    /** Ticked for HR. */
    public const READY = 'ready';

    /** Could be someone already here, spelled another way. Not ticked: HR looks. */
    public const LOOK = 'look';

    public const ERROR = 'error';

    public const MINUTES = 30;

    public const OLD = 'That list is out of date. Choose the file again.';

    public const CHANGED = 'Something changed since the list was checked, so nobody was added. Choose the file again.';

    public const NOBODY = 'Tick at least one person.';

    public function __construct(private RosterRows $roster, private EmployeeGroups $groups) {}

    /**
     * @param  list<array{row: int, name: string, email: string, group: string}>  $rows
     * @return list<array{row: int, name: string, email: string, group: string, status: string, why: ?string}>
     */
    public function check(Employer $employer, array $rows): array
    {
        $groups = $this->groupsOf($employer);
        $people = $employer->employees()->orderBy('id')->get()->map(fn (Employee $e) => [$e, NameMatch::key($e->display_name)]);
        $listed = $employer->employees()->whereNotNull('invite_email')->pluck('invite_email')->map(strtolower(...))->flip();
        $invited = Invitation::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->where('organization_id', $employer->id)
            ->whereNotNull('employee_id')->where(fn ($q) => $q->whereNotNull('accepted_at')->orWhere(fn ($q) => $q->open()))->pluck('email')->map(strtolower(...))->flip();

        $names = $emails = $checked = [];
        foreach ($rows as $row) {
            $key = NameMatch::key($row['name']);
            $email = strtolower($row['email']);
            $error = self::formula($row) ?? self::nameProblem($row['name'], $key) ?? self::emailProblem($email)
                ?? match (true) {
                    $email !== '' && isset($emails[$email]) => "The same email as row {$emails[$email]}.",
                    $email !== '' && ($listed->has($email) || $invited->has($email)) => 'You already added or invited someone with this email.',
                    $row['group'] !== '' && ! isset($groups[mb_strtolower($row['group'])]) => $employer->isBuilding() ? 'Buildings have no groups. Leave that column out.' : 'You have no group with that name. Add it under Groups first, or leave the cell empty.',
                    default => null,
                };
            $look = $error === null ? $this->looksLike($key, $names, $people) : null;
            $checked[] = $row + ['status' => $error !== null ? self::ERROR : ($look !== null ? self::LOOK : self::READY), 'why' => $error ?? $look];
            if ($error === null) {
                $names[$row['row']] = $key;
                $email !== '' && $emails[$email] = $row['row'];
            }
        }

        return $checked;
    }

    /** The rows that may be added, for the page to carry: unreadable without APP_KEY, and only good for this person, employer and half hour. */
    public function seal(Employer $employer, User $by, array $checked): string
    {
        $rows = array_values(array_filter($checked, fn (array $row) => $row['status'] !== self::ERROR));

        return Crypt::encryptString(json_encode(['for' => 'employee-list', 'employer' => $employer->id, 'by' => $by->id, 'until' => now()->addMinutes(self::MINUTES)->getTimestamp(), 'rows' => $rows], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<int>  $ticked  row numbers
     * @param  Closure(list<Employee>): void  $whenAdded  runs last, inside the transaction
     *
     * @throws InvalidArgumentException with the plain reason; nobody was added
     */
    public function add(Employer $employer, User $by, string $sealed, array $ticked, Closure $whenAdded): void
    {
        $rows = $this->open($employer, $by, $sealed);
        if ($ticked === []) {
            throw new InvalidArgumentException(self::NOBODY);
        }

        DB::transaction(function () use ($employer, $by, $rows, $ticked, $whenAdded) {
            Employer::whereKey($employer->id)->lockForUpdate()->firstOrFail();
            Employee::where('employer_id', $employer->id)->orderBy('id')->lockForUpdate()->get();

            $now = $this->check($employer, array_map(fn (array $row) => array_diff_key($row, ['status' => 1, 'why' => 1]), $rows));
            $chosen = array_filter($now, fn (array $row) => in_array($row['row'], $ticked, true));
            if ($now !== $rows || count($chosen) !== count(array_unique($ticked))) {
                throw new InvalidArgumentException(self::CHANGED);
            }

            $groups = $this->groupsOf($employer);
            $added = $into = [];
            foreach ($chosen as $row) {
                $added[] = $person = $this->roster->add($employer, preg_replace('/\s+/u', ' ', $row['name']));
                if ($row['email'] !== '' && ListInvites::on()) {   // no email, no reason to keep an address
                    $person->forceFill(['invite_email' => strtolower($row['email'])])->save();
                }
                if ($row['group'] !== '') {
                    $into[$groups[mb_strtolower($row['group'])]->id][] = $person->id;
                }
            }
            foreach ($into as $group => $ids) {
                $this->groups->move($employer, $ids, EmployeeGroup::findOrFail($group), $by);
            }
            $whenAdded($added);
        });
    }

    /** @return list<array<string, mixed>> */
    private function open(Employer $employer, User $by, string $sealed): array
    {
        try {
            $held = json_decode(Crypt::decryptString($sealed), true);
        } catch (DecryptException) {
            throw new InvalidArgumentException(self::OLD);
        }
        if (! is_array($held) || ($held['for'] ?? null) !== 'employee-list' || $held['employer'] !== $employer->id || $held['by'] !== $by->id || $held['until'] < now()->getTimestamp()) {
            throw new InvalidArgumentException(self::OLD);
        }

        return $held['rows'];
    }

    /** @return array<string, EmployeeGroup> by name in small letters */
    private function groupsOf(Employer $employer): array
    {
        return EmployeeGroup::where('employer_id', $employer->id)->whereNull('archived_at')->get()->keyBy(fn (EmployeeGroup $g) => mb_strtolower($g->name))->all();
    }

    /** A spreadsheet runs a cell that starts like this. Refused, not repaired: no name or address starts that way. */
    private static function formula(array $row): ?string
    {
        foreach (['name' => 'name', 'email' => 'email', 'group' => 'group'] as $cell => $called) {
            if (preg_match('/^[=+\-@|\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}\x{2212}]/u', $row[$cell]) === 1) {
                return "The {$called} starts like a spreadsheet formula. Remove the sign at the start.";
            }
        }

        return null;
    }

    private static function nameProblem(string $name, string $key): ?string
    {
        return match (true) {
            $name === '' => 'There is no name.',
            mb_strlen($name) < 2 || mb_strlen($name) > 80 => 'A name has 2 to 80 letters.',
            // Hidden marks (zero width, right-to-left), tabs and line breaks.
            preg_match('/\p{C}|[\x{2028}\x{2029}]/u', $name) === 1 => 'The name has hidden characters. Type it again in your file.',
            preg_match('/^[\p{L}\p{M}\p{N} .,\'’`\-()\x{B7}]+$/u', $name) !== 1 || preg_match('/\p{L}/u', $name) !== 1 => 'The name has characters that names don\'t have.',
            $key === '' => 'We can\'t read this name. Add this person on the People page.',
            default => null,
        };
    }

    private static function emailProblem(string $email): ?string
    {
        if ($email === '') {
            return null;
        }

        return strlen($email) > 254 || ! PlainEmail::is($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false ? 'The email address isn\'t right.' : Invitations::emailRefusal($email);
    }

    /**
     * @param  array<int, string>  $names  the keys of the rows before this one
     * @param  Collection<int, array{Employee, string}>  $people
     */
    private function looksLike(string $key, array $names, $people): ?string
    {
        foreach ($people as [$person, $theirs]) {
            if (NameMatch::close($key, $theirs)) {
                return $person->hasLeft()
                    ? "Looks like {$person->publicLabel()}, who left. If they're back, press \"They're back\" on People instead."
                    : "Looks like {$person->publicLabel()}, who is on your list. Tick only if this is someone else.";
            }
        }
        $row = array_find_key($names, fn (string $theirs) => NameMatch::close($key, $theirs));

        return $row === null ? null : "Looks like row {$row}. Tick only if this is someone else.";
    }
}
