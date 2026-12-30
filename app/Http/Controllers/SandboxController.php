<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Merchant\PayCodeController;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxAiBudget;
use App\Services\Sandbox\SandboxDistricts;
use App\Services\Sandbox\SandboxFiles;
use App\Services\Sandbox\SandboxMerchant;
use App\Services\Sandbox\SandboxRoutes;
use App\Services\Sandbox\SandboxUserProvider;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use Database\Seeders\SandboxSecondDistrictSeeder;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Try it yourself" (ADR 0045): start a private copy of the demo, switch
 * roles in it, start over, leave. The live site's judge rules are untouched:
 * these pages run on the sandbox's own session (UseSandbox), where no live
 * login exists.
 */
class SandboxController extends Controller
{
    public const PREPARING = 'The sandbox is being prepared — try again in a minute.';

    public function __construct(private Sandbox $sandbox, private SandboxFiles $files, private SandboxDistricts $districts) {}

    /** The explainer with the Start button. Inside a sandbox, its checklist instead. */
    public function show(Request $request): View|RedirectResponse
    {
        if (Sandbox::active()) {
            return redirect()->route('sandbox.home');
        }

        return view('sandbox.show', [
            'ended' => $request->boolean('ended'),
            'ready' => $this->files->hasTodaysTemplate(),
        ]);
    }

    /** Start a sandbox, or start over (the old one is deleted: one per browser). */
    public function start(Request $request): Response
    {
        // Starting over deletes the sandbox this browser has: ask first (no limits used yet).
        if ($this->sandbox->id() !== null && ($ask = Confirmations::startSandboxOver()->unconfirmed($request))) {
            return $ask;
        }

        // Counted in the live cache store, per visitor IP, so starting over inside a sandbox counts too.
        $limiter = new RateLimiter(Cache::store($this->sandbox->mainCacheStore()));
        $key = 'sandbox-create:'.$request->ip();
        $perHour = (int) config('sandbox.creations_per_hour');
        $back = fn (string $error) => Sandbox::active()
            ? redirect()->route('sandbox.home')->with('error', $error)
            : redirect()->route('sandbox.show')->with('error', $error);

        if ($limiter->tooManyAttempts($key, $perHour)) {
            return $back("You've started {$perHour} sandboxes from here in the last hour. Try again in ".ceil($limiter->availableIn($key) / 60).' minutes.');
        }

        $this->files->prune();
        if (! $this->files->hasTodaysTemplate()) {
            return $back(self::PREPARING);
        }

        $previous = $this->sandbox->id();
        $others = $this->files->liveCount() - ($previous !== null ? 1 : 0);
        if ($others >= (int) config('sandbox.max_live')) {
            return $back('Every sandbox is in use right now. Each one lasts 24 hours; please try again later.');
        }

        $limiter->hit($key, 3600);
        $token = SandboxFiles::newToken();
        $id = SandboxFiles::idFor($token);
        $this->files->createFromTemplate($id);

        if ($previous !== null) {
            $this->sandbox->deactivate();
            $this->files->destroy($previous);
        }

        $this->sandbox->activate($id);
        // A fresh copy starts in the demo district (ADR 0047 step 4).
        $this->districts->forget();
        // The landing page's button for buildings starts as their manager (ADR 0062); everything else as the employer.
        $asManager = $request->input('as') === 'building_manager';
        $this->goToTheBuildings($as = $asManager ? 'building_manager' : 'employer');
        $this->signInAs($as);
        $request->session()->regenerate();

        Cookie::queue(Cookie::make(Sandbox::COOKIE, $token, (int) config('sandbox.lifetime_hours') * 60, '/', null, null, true, false, 'lax'));

        if ($asManager) {
            return redirect()->route('building.home')->with('status', 'Your sandbox is ready. You are the building manager of two fictional buildings.');
        }

        return redirect()->route('sandbox.home')->with('status', $previous ? 'Started over with a fresh copy of the demo.' : 'Your sandbox is ready. You are the employer (HR).');
    }

    /** The "Try this" checklist. */
    public function home(Request $request, SandboxAiBudget $budget): View
    {
        if (! $request->user()) {
            $this->signInAs('employer');
        }

        return view('sandbox.home', [
            'expiresAt' => $this->files->expiresAt($this->sandbox->id()),
            'aiLeft' => max(0, (int) config('sandbox.ai_calls_per_sandbox') - $budget->usedInThisSandbox()),
        ]);
    }

    /** The role bar: one click, no password. Only inside a sandbox (route middleware sandbox:active). */
    public function role(Request $request, SandboxMerchant $merchants): RedirectResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::in(array_keys(SandboxRoutes::ROLES))],
            // A checklist step: opens that step's page, which must belong to the same role.
            'step' => ['nullable', 'integer', Rule::in(array_keys(SandboxRoutes::CHECKLIST))],
            // Which merchant to be (the role bar's list, "See this as the merchant"); merchant only.
            'merchant_id' => ['nullable', 'integer', 'prohibited_unless:role,merchant'],
        ]);
        // The Merchant role follows where the money went (ADR 0045 addendum). Checked before
        // anyone is signed in, so a forged id changes nothing.
        $merchant = null;
        if ($data['role'] === 'merchant') {
            $merchant = isset($data['merchant_id'])
                ? $merchants->pickable()->firstWhere('id', (int) $data['merchant_id'])
                : $merchants->default();
            abort_if($merchant === null, 404);
        }
        $this->goToTheBuildings($data['role']);
        $user = $this->signInAs($data['role']);

        [$label, , $landing] = SandboxRoutes::ROLES[$data['role']];
        if ($merchant !== null) {
            $merchants->linkTo($merchant, $user);
            // A pay code looked up as another merchant isn't carried over.
            $request->session()->forget(PayCodeController::SESSION_KEY);
            $label .= " ({$merchant->name})";
        }
        $request->session()->regenerate();

        $step = isset($data['step']) ? SandboxRoutes::CHECKLIST[(int) $data['step']] : null;
        $fragment = '';
        if ($step !== null && $step[2] === $data['role']) {
            $landing = $step[3];
            $fragment = isset($step[4]) ? '#'.$step[4] : '';
        }
        // The report opens on this month, so far: what was just given and spent is in it.
        $query = $step !== null && (int) $data['step'] === SandboxRoutes::BUILDING_REPORT_STEP ? ['period' => now(config('fraud.timezone'))->format('Y-m')] : [];

        return redirect()->to(route($landing, $query).$fragment)->with('status', "You're now the {$label}.");
    }

    /**
     * The district choice (ADR 0047 step 4): remember the district and sign in
     * as the same role there (the reviewer is the same login in every district).
     */
    public function district(Request $request): RedirectResponse
    {
        $data = $request->validate(['district' => ['required', 'string', 'max:100']]);
        $district = $this->districts->all()->firstWhere('slug', $data['district']);
        abort_if($district === null, 404);

        $this->districts->choose($district);
        $key = SandboxRoutes::keyFor(app(CurrentOrganization::class)->current($request->user())) ?? 'employer';
        // The buildings are in one district only: elsewhere, the usual role that is closest.
        if ($district->slug !== SandboxSecondDistrictSeeder::SLUG) {
            $key = ['building_manager' => 'employer', 'resident' => 'employee'][$key] ?? $key;
        }
        $user = $this->signInAs($key);
        [$label, , $landing] = SandboxRoutes::ROLES[$key];
        if ($key === 'merchant') {
            $label .= ' ('.$user->merchant?->name.')';
        }
        // A pay code looked up as another district's merchant isn't carried over.
        $request->session()->forget(PayCodeController::SESSION_KEY);
        $request->session()->regenerate();

        return redirect()->route($landing)->with('status', "You're now the {$label} in {$district->name}.");
    }

    /** Delete this sandbox and go back to the live site, signed in (or not) as before. */
    public function exit(Request $request): Response
    {
        if ($ask = Confirmations::exitSandbox()->unconfirmed($request)) {
            return $ask;
        }

        Auth::guard(Sandbox::GUARD)->logout();
        $request->session()->invalidate();
        // Deleted as soon as this request is finished with it (UseSandbox).
        $this->sandbox->endAfterRequest();

        Cookie::queue(Cookie::forget(Sandbox::COOKIE));
        Cookie::queue(Cookie::forget(Sandbox::SESSION_COOKIE));

        return redirect()->route('home');
    }

    /** The demo buildings are in the second district: their two roles move the visitor there (ADR 0062). */
    private function goToTheBuildings(string $key): void
    {
        if (in_array($key, SandboxRoutes::BUILDING_ROLES, true)) {
            $this->districts->choose($this->districts->all()->firstWhere('slug', SandboxSecondDistrictSeeder::SLUG) ?? abort(404));
        }
    }

    private function signInAs(string $key): User
    {
        // That district's login for the role (ADR 0047 step 4); the reviewer is one for every district.
        $user = User::where('email', $this->districts->email($key))->first();
        abort_unless(SandboxUserProvider::isSandboxUser($user), 404);
        Auth::guard(Sandbox::GUARD)->login($user);

        // The session acts for that login's membership in the role (ADR 0047 step 5): a
        // sandbox login has exactly one, so no "Choose where to go"; the building manager has two
        // and starts at the first, the larger building.
        $membership = OrganizationMembership::where('user_id', $user->id)->active()
            ->where('role', SandboxRoutes::ROLES[$key][1]->value)->orderBy('id')->first();
        $membership === null
            ? session()->forget(CurrentOrganization::SESSION_KEY)
            : session()->put(CurrentOrganization::SESSION_KEY, $membership->id);

        return $user;
    }
}
