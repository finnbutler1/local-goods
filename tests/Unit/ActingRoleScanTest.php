<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Since ADR 0047 step 5 the current membership decides access, through
 * User::hasRole() and User::actingRole(); users.role is still written but
 * decides nothing. This scan fails on any read of `->role` (a user's stored
 * role) in app/, routes/ or resources/views beyond the reads listed here,
 * each with why it is not an access decision. A membership's own role
 * (`$m->role`, `$membership->role`, `$current->role`) is not a user's and
 * isn't counted.
 */
class ActingRoleScanTest extends TestCase
{
    /** file => [reads, why] */
    private const ALLOWED = [
        'app/Models/User.php' => [1, 'isReadOnly(): judges have no membership and are still known by users.role.'],
        'app/Support/CurrentOrganization.php' => [1, 'current(): with several memberships and no choice, the default is the one users.role names (ADR 0047 §1).'],
        'app/Services/Memberships/MembershipTopUp.php' => [1, 'The bridge gives each login the membership its stored role implies.'],
        'app/Services/Sandbox/SandboxMerchant.php' => [1, 'Which login may be linked: the sandbox merchant login, by its stored role.'],
        'app/Services/ReviewerLinks.php' => [2, 'Magic links only ever open a judge account (stored role).'],
        'app/Http/Controllers/Admin/ReviewerController.php' => [2, 'Reviewer rows are judge accounts (stored role).'],
        'app/Http/Controllers/BidAdmin/PeopleController.php' => [1, 'A removed membership\'s own role, in the flash message (ADR 0047 step 7).'],
        'app/Console/Commands/DisableTwoStepSignIn.php' => [2, 'Prints and logs the account type of the account it changes.'],
        'app/Console/Commands/UpdateDemoEmails.php' => [2, 'Matches the shared demo logins by their stored role.'],
        'app/Models/MerchantApplicationEvent.php' => [1, 'Labels who took a step in an application, by account type.'],
        'resources/views/admin/accounts.blade.php' => [1, 'The platform admin\'s list of accounts shows each account type.'],
        'resources/views/admin/feedback.blade.php' => [1, 'The feedback inbox shows who sent it, by account type.'],
        'resources/views/account/data.blade.php' => [3, 'What we store: the stored role itself, and an invitation\'s own role in How you joined and Invites you sent.'],
        'app/Services/Email/InviteEmails.php' => [1, 'The invitation\'s own role, named in the invite email (ADR 0047 step 10).'],
        'app/Services/Invitations/Invitations.php' => [9, 'An invitation\'s or removed membership\'s own role (what it invites to or gave), never a user\'s (ADR 0047 steps 6, 7 and 8).'],
        'app/Services/Memberships/RevokeMembership.php' => [3, 'The locked membership row\'s own role ($row), never a user\'s.'],
        'resources/views/employer/people.blade.php' => [1, 'A membership\'s own role ($row[\'membership\']), shown as HR admin or Employee.'],
        'resources/views/bid-admin/people.blade.php' => [1, 'A membership\'s own role ($row[\'membership\']), shown as BID admin, HR admin or Merchant login (ADR 0047 step 7).'],
        'resources/views/invitations/partials/pending.blade.php' => [1, 'An invitation\'s own role, shown in the pending list.'],
        'resources/views/invite/accept.blade.php' => [2, 'An invitation\'s own role, said on the accept page.'],
        'resources/views/components/app-shell.blade.php' => [1, 'The menu for a login with no membership yet (its pages say "not linked").'],
    ];

    /** A user's stored role: `->role` not followed by `(` or a word character, on a variable that isn't a membership. */
    private const PATTERN = '/(?<!\$m|\$membership|\$current|\$r|\$m\?|\$current\?|first\(\))->role(?![\w(])/';

    public function test_users_role_is_read_only_where_listed(): void
    {
        $found = [];
        foreach (['app', 'routes', 'resources/views'] as $dir) {
            foreach (File::allFiles(base_path($dir)) as $file) {
                $path = str_replace(base_path().'/', '', $file->getPathname());
                $count = preg_match_all(self::PATTERN, $file->getContents());
                if ($count > 0) {
                    $found[$path] = $count;
                }
            }
        }
        ksort($found);

        $expected = array_map(fn (array $entry) => $entry[0], self::ALLOWED);
        ksort($expected);

        $this->assertSame($expected, $found,
            'A new read of users.role: access must use hasRole()/actingRole() (the current membership). '
            .'If it truly isn\'t an access decision, list it in ALLOWED with why.');
    }

    public function test_the_scan_sees_a_stored_role_read_and_skips_a_membership_role(): void
    {
        $this->assertSame(1, preg_match_all(self::PATTERN, '$user->role === Role::Employee'));
        $this->assertSame(1, preg_match_all(self::PATTERN, 'auth()->user()?->role'));
        $this->assertSame(0, preg_match_all(self::PATTERN, '$m->role === $x; $membership->role; $current?->role; $user->role(Role::X)'));
    }
}
