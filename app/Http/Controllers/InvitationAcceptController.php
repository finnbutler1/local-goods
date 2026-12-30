<?php

namespace App\Http\Controllers;

use App\Actions\Fortify\PasswordValidationRules;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Email\EmailVerification;
use App\Services\Invitations\InvitationNotValid;
use App\Services\Invitations\Invitations;
use App\Services\Sandbox\Sandbox;
use App\Support\CurrentOrganization;
use App\Support\EmailDelivery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opening and using an invite link (ADR 0047 §4, step 6).
 *
 * /invite#<id>.<token>: the page's script posts the part after # (it never
 * reaches a server log). A good link puts the invitation id and a
 * fingerprint of its hash in the session (never the token) and goes to
 * /invite/accept, which shows the employer and role and one of: make an
 * account, sign in to accept, accept, or "you're signed in as someone
 * else". Every miss, whatever the reason, gets the same plain page.
 *
 * This is not open sign-up: an account is made only from an open invite,
 * for the invite's email. Opened from the emailed link (ADR 0047 step 10),
 * its proof shows the person reads that inbox, so the address counts as
 * confirmed (the session keeps only "proved", never the proof). From the
 * copy link it doesn't: a new account then confirms its email first, and
 * with email off we can't check the address at all, and the page says so.
 */
class InvitationAcceptController extends Controller
{
    use PasswordValidationRules;

    public const SESSION_KEY = 'invitation';

    public function show(): View
    {
        return view('invite.open');
    }

    public function open(Request $request, Invitations $invitations): Response
    {
        $link = (string) $request->validate(['link' => ['nullable', 'string', 'max:500']])['link'];
        $invitation = $invitations->forLink(Str::afterLast($link, '#'));
        if ($invitation === null) {
            return $this->notValid();
        }

        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, [
            'id' => $invitation->id,
            'fingerprint' => Invitations::sessionFingerprint($invitation),
            'proved' => $invitations->proofMatches($invitation, Str::afterLast($link, '#')),
        ]);

        return redirect()->route('invite.show');
    }

    public function accept(Request $request, Invitations $invitations): View|Response
    {
        $invitation = $invitations->fromSession($request->session()->get(self::SESSION_KEY));
        // Their wallet's own login if it has one, whatever address the invite went to (ADR 0061).
        $owner = $invitation ? Invitations::ownerOf($invitation) : null;
        $account = $owner ?? ($invitation ? User::where('email', $invitation->email)->first() : null);
        if ($invitation === null || ($account && ($account->isReadOnly() || $account->revoked_at !== null))) {
            return $this->notValid();
        }
        $user = $request->user();
        $state = match (true) {
            Sandbox::active() => 'sandbox',
            $user !== null && Invitations::isFor($invitation, $user) => 'accept',
            $user !== null => 'other',
            $account !== null => 'sign-in',
            default => 'new',
        };
        if ($state === 'sign-in') {
            $request->session()->put('url.intended', route('invite.show'));
        }

        return view('invite.accept', [
            'invitation' => $invitation->load('invitedBy'), 'state' => $state, 'user' => $user,
            'emailProved' => $this->emailProved($request),
            'emailOn' => EmailDelivery::active(),
            'hasOwner' => $owner !== null,
        ]);
    }

    public function store(Request $request, Invitations $invitations): Response
    {
        $invitation = $invitations->fromSession($request->session()->get(self::SESSION_KEY));
        if ($invitation === null) {
            return $this->notValid();
        }

        try {
            [$membership, $user] = Sandbox::active()
                ? $this->acceptInSandbox($request, $invitation, $invitations)
                : $this->acceptLive($request, $invitation, $invitations);
        } catch (InvitationNotValid) {
            $request->session()->forget(self::SESSION_KEY);

            return $this->notValid();
        } catch (InvalidArgumentException $e) {
            return redirect()->route('invite.show')->with('error', $e->getMessage());
        }
        if ($membership === null) {
            return redirect()->route('invite.show');
        }

        $request->session()->forget(self::SESSION_KEY);
        if ($request->user()?->is($user) !== true) {
            Auth::guard(Sandbox::active() ? Sandbox::GUARD : null)->login($user);
            $request->session()->passwordConfirmed();   // chosen a moment ago: new staff go straight to two-step setup
        }
        $request->session()->regenerate();
        $request->session()->put(CurrentOrganization::SESSION_KEY, $membership->id);
        app(CurrentOrganization::class)->forget();
        // A new account from the copy link confirms its address (ADR 0047 step 10); after commit; off = nothing.
        app(EmailVerification::class)->send($user);

        // Straight to the new membership's dashboard (it is the session's choice now): a second redirect would drop the message.
        return redirect()->route($membership->role->dashboardRoute())->with('status', 'Welcome. You now have access as '.$membership->role->label().' at '.$membership->organizationName().'.'
            .(Sandbox::active() ? ' Switching role in the bar above leaves this login: the link was used up.' : ''));
    }

    /** @return array{0: ?OrganizationMembership, 1: ?User} */
    private function acceptLive(Request $request, Invitation $invitation, Invitations $invitations): array
    {
        $user = $request->user();
        if ($user !== null) {
            if (! Invitations::isFor($invitation, $user)) {
                return [null, null];
            }

            return [$invitations->accept($invitation, $user, null, $this->emailProved($request)), $user];
        }
        if (Invitations::ownerOf($invitation) !== null || User::where('email', $invitation->email)->exists()) {
            return [null, null];   // sign in first (the page says so)
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['required', 'string', 'max:254', function ($attribute, $value, $fail) use ($invitation) {
                if (strtolower(trim((string) $value)) !== $invitation->email) {
                    $fail('Type the email address this invite was sent to.');
                }
            }],
            'password' => $this->passwordRules(),
        ]);
        $membership = $invitations->accept($invitation, null, ['name' => $data['name'], 'password' => $data['password']], $this->emailProved($request));

        return [$membership, User::where('email', $invitation->email)->firstOrFail()];
    }

    /** Opened from the emailed link (its proof matched), in this session. */
    private function emailProved(Request $request): bool
    {
        return ($request->session()->get(self::SESSION_KEY)['proved'] ?? false) === true;
    }

    /**
     * Inside a sandbox every login is fictional and has no password: the
     * invitee is made (or found) in this sandbox file and the shared
     * session signs in as them.
     *
     * @return array{0: OrganizationMembership, 1: User}
     */
    private function acceptInSandbox(Request $request, Invitation $invitation, Invitations $invitations): array
    {
        $existing = Invitations::ownerOf($invitation) ?? User::where('email', $invitation->email)->first();
        if ($existing !== null) {
            return [$invitations->accept($invitation, $existing), $existing];
        }
        $name = $request->validate(['name' => ['required', 'string', 'min:2', 'max:255']])['name'];
        $membership = $invitations->accept($invitation, null, ['name' => $name, 'password' => Str::random(64)]);

        return [$membership, User::where('email', $invitation->email)->firstOrFail()];
    }

    private function notValid(): Response
    {
        return response()->view('invite.not-valid', [], 404);
    }
}
