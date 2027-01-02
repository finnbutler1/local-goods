@props([
    'title',
    'active' => null,
    // The district the page is about (ADR 0047 step 4): CurrentOrganization::contextLine() when not given.
    'context' => null,
    // Only for the signed-out /styleguide: which role's menu to show.
    'preview' => null,
    // False only where the page prints its own notice (a demo's impact report).
    'printNotice' => true,
    // What an employee or resident has left, in cents: always in sight on their own pages (ADR 0066).
    'balance' => null,
])

{{-- Signed-in app layout: sidebar on desktop, bottom tab bar on mobile, top
     bar with the signed-in user, their role and Log out. The menu items come
     from the user's role (App\Enums\Role::navigation()). --}}
@php
    $user = auth()->user();
    // The honesty labels follow the world (ADR 0047 step 8): "fictional" only where it is true.
    $demoWorld = \App\Support\HonestyLabels::demoFor($user);
    $context ??= app(\App\Support\CurrentOrganization::class)->contextLine($user);
    $userName = $user?->name ?? 'Design system';
    // The current membership's role (ADR 0047 step 5). A login with no active one gets the menu of its
    // most recently removed membership; with none at all, only Home (its pages say "not linked";
    // users.role is retired, ADR 0047 step 11).
    $role = $user?->actingRole() ?? $user?->accountType() ?? $preview;
    // "Building manager" and "Resident" in a residential building (ADR 0062).
    $membership = app(\App\Support\CurrentOrganization::class)->current($user);
    $roleLabel = $membership?->roleLabel() ?? $role?->label() ?? 'No organization yet';
    $tagline = ($membership?->employer()?->organizationKind() ?? \App\Enums\OrganizationKind::Employer)->tagline();
    // A judge viewing as another role sees that role's menu, read-only.
    $viewAs = \App\Support\ViewAs::current(request());
    $menuRole = $viewAs ?? $role;
    $groups = $menuRole?->navigationGroups() ?? [];
    $grouped = $menuRole?->hasGroupedNavigation() ?? false;
    $nav = $menuRole?->navigation() ?? [];
    // A residential building's manager has their own pages (ADR 0062).
    $ownMenu = $menuRole === \App\Enums\Role::EmployerAdmin && ! $viewAs ? app(\App\Support\CurrentOrganization::class)->employer($user)?->organizationKind()->managerNavigation() : null;
    if ($ownMenu !== null) {
        $nav = $ownMenu;
        $groups = ['main' => ['label' => null, 'items' => $nav]];
    }
    if ($menuRole === null) {
        $nav = ['dashboard' => ['label' => 'Home', 'short' => 'Home', 'route' => 'dashboard', 'icon' => 'M3.75 12 12 4.5l8.25 7.5M5.25 10.5v9h4.5v-5.25h4.5v5.25h4.5v-9']];
        $groups = ['main' => ['label' => null, 'items' => $nav]];
    }
    // Personal contacts only vote (ADR 0019): one menu item, no view-as.
    $votingOnly = (bool) $user?->isPersonalContact();
    if ($votingOnly) {
        $grouped = false;
        $nav = ['dashboard' => ['label' => 'Voting closed', 'short' => 'Closed', 'route' => 'adjudication.show', 'icon' => 'M12 3.75v16.5M7.5 20.25h9M4.5 7.5h15M6.75 7.5 3.75 13.5a3 3 0 0 0 6 0L6.75 7.5Zm10.5 0-3 6a3 3 0 0 0 6 0l-3-6Z']];
        $groups = ['main' => ['label' => null, 'items' => $nav]];
    }
    if ($role === \App\Enums\Role::Judge && $viewAs) {
        $judgeHome = ['judge-home' => ['label' => 'Judge Home', 'short' => 'Judge', 'route' => 'judge.dashboard', 'icon' => 'M3.75 12 12 4.5l8.25 7.5M5.25 10.5v9h4.5v-5.25h4.5v5.25h4.5v-9']];
        $nav = $judgeHome + $nav;
        $groups = ['judge' => ['label' => null, 'items' => $judgeHome]] + $groups;
    }
    // Inside a "Try it yourself" sandbox (ADR 0045): only the pages a sandbox opens, with its checklist first.
    $inSandbox = \App\Services\Sandbox\Sandbox::active();
    if ($inSandbox) {
        $sandboxOnly = fn (array $items) => array_filter($items, fn ($item) => \App\Services\Sandbox\SandboxRoutes::allows($item['route']));
        $tryThis = ['sandbox' => ['label' => 'Try This', 'short' => 'Try', 'route' => 'sandbox.home', 'icon' => 'M4.5 12.75l6 6 9-13.5']];
        $groups = array_filter(array_map(fn ($group) => ['label' => count($sandboxOnly($group['items'])) > 1 ? $group['label'] : null, 'items' => $sandboxOnly($group['items'])], $groups), fn ($group) => $group['items'] !== []);
        $groups = ['sandbox' => ['label' => null, 'items' => $tryThis]] + $groups;
        $nav = $tryThis + $sandboxOnly($nav);
    }
    // Unread (status New) feedback, shown on the platform admin's Feedback item.
    $unreadFeedback = $role === \App\Enums\Role::PlatformAdmin && ! $viewAs
        ? \App\Models\Feedback::where('status', \App\Enums\FeedbackStatus::New)->count() : 0;
    $initials = collect(explode(' ', $userName))
        ->map(fn ($w) => mb_substr($w, 0, 1))->take(2)->implode('');
    $menuIcon = 'M4 7h16M4 12h16M4 17h16';
    if ($grouped) {
        // Phone bar: Home, the role's two pinned pages, and a Menu button with every group.
        $tabNav = array_intersect_key($nav, array_flip([$inSandbox ? 'sandbox' : 'home', ...$menuRole->pinnedNavigation()]));
        $tabMore = [];
        $sideNav = $sideMore = [];
    } else {
        // Flat menus (ADR 0025): the sidebar shows up to 5 items and the phone tab bar
        // up to 4. Past that, the first in this list stay and the rest go into a More menu.
        $priority = ['sandbox', 'dashboard', 'explore', 'pay', 'wallet', 'judge-home', 'menu', 'business-model', 'people', 'reports'];
        $split = function (array $items, int $max) use ($priority): array {
            if (count($items) <= $max) {
                return [$items, []];
            }
            $rank = fn ($key) => ($i = array_search($key, $priority, true)) === false ? PHP_INT_MAX : $i;
            $keep = collect(array_keys($items))->sortBy($rank)->take($max - 1)->values()->all();

            return [array_merge(array_flip($keep), array_intersect_key($items, array_flip($keep))), array_diff_key($items, array_flip($keep))];
        };
        [$sideNav, $sideMore] = $split($nav, 5);
        [$tabNav, $tabMore] = $split($nav, 4);
    }
    // Literal class names so Tailwind includes them in the build.
    $tabColumns = [1 => 'grid-cols-1', 2 => 'grid-cols-2', 3 => 'grid-cols-3', 4 => 'grid-cols-4'][count($tabNav) + ($tabMore || $grouped ? 1 : 0)];
    $moreIcon = 'M5 12h.01M12 12h.01M19 12h.01';
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <x-brand-head />
    <title>{{ $title }} · Local Goods</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-page font-sans text-ink antialiased">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 rounded-full bg-accent px-4 py-2 font-semibold text-on-accent">Skip to content</a>
    {{-- The page's toast area. Inside a sandbox the server's message sits under the bar instead,
         so the floating area starts empty there; toasts made in the page always float. --}}
    {{-- Empty strings, not null: a null prop falls back to the session default. --}}
    @if ($inSandbox)<x-flash host status="" notice="" error="" />@else<x-flash host />@endif
    @php
        // Merchant sale pop-up (App\Support\SaleAlert): on every page the signed-in merchant opens.
        // The payment this tab just confirmed is skipped; its own toast already says so.
        $saleAlert = \App\Support\SaleAlert::forPage($user, session(\App\Http\Controllers\Merchant\PayCodeController::RESULT_KEY));
    @endphp
    @if ($saleAlert)
        {{-- Without JavaScript nothing polls: reload the dashboard to see new sales. --}}
        <div hidden data-sale-alert data-sale-alert-url="{{ $saleAlert['url'] }}" data-sale-alert-merchant="{{ $saleAlert['merchant'] }}" data-sale-alert-after="{{ $saleAlert['after'] }}" data-sale-alert-scope="{{ $saleAlert['scope'] }}" data-sale-alert-since="{{ $saleAlert['since'] }}" @if ($saleAlert['own']) data-sale-alert-own="{{ $saleAlert['own'] }}" @endif></div>
    @endif

    @if ($decisions = \App\Services\Reviews\PaymentDecisions::forPage($user))
        {{-- Says when a waiting payment is decided (resources/js/decisions.js). Without JavaScript: reload. --}}
        <div hidden data-decisions data-decisions-url="{{ $decisions['url'] }}" data-decisions-after="{{ $decisions['after'] }}" data-decisions-scope="{{ $decisions['scope'] }}"></div>
    @endif

    {{-- Desktop sidebar --}}
    <aside class="fixed inset-y-0 left-0 z-30 hidden w-64 flex-col bg-night text-on-night lg:flex">
        <div class="px-6 pt-6 pb-8">
            <a href="{{ route('home') }}" class="inline-block rounded-lg" aria-label="Local Goods home">
                <x-logo :on-dark="true" class="h-8 w-auto" />
            </a>
            <p class="mt-2 text-sm font-semibold text-night-muted">{{ $tagline }}</p>
        </div>
        <nav aria-label="App" class="flex-1 overflow-y-auto px-4">
            @if ($grouped)
                <x-nav-groups :groups="$groups" :active="$active" :unread="$unreadFeedback" variant="side" />
            @else
            <ul class="side-nav-line space-y-0.5 pl-3.5">
                @foreach ($sideNav as $key => $item)
                    <li>
                        <a href="{{ route($item['route']) }}" @if ($active === $key) aria-current="page" @endif
                           class="side-nav-item group relative flex min-h-11 items-center gap-3 rounded-lg px-3 py-2 font-semibold text-night-muted hover:bg-night-soft hover:text-on-night aria-[current=page]:bg-night-soft aria-[current=page]:font-bold aria-[current=page]:text-on-night">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="size-5 shrink-0" aria-hidden="true"><path d="{{ $item['icon'] }}"/></svg>
                            {{ $item['label'] }}
                            @if ($key === 'feedback' && $unreadFeedback > 0)
                                <span class="tabular ml-auto rounded-full bg-night-accent px-2 py-0.5 text-xs font-semibold text-night">{{ $unreadFeedback }}<span class="sr-only"> unread</span></span>
                            @endif
                        </a>
                    </li>
                @endforeach
                @if ($sideMore)
                    <li>
                        <x-menu id="nav-more" align="left" button-class="flex min-h-11 w-full items-center gap-3 rounded-lg px-3 py-2 font-semibold text-night-muted hover:bg-night-soft hover:text-on-night aria-expanded:bg-night-soft aria-expanded:text-on-night">
                            <x-slot:trigger>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" class="size-5 shrink-0" aria-hidden="true"><path d="{{ $moreIcon }}"/></svg>
                                More
                                @if (($active !== null && array_key_exists($active, $sideMore)))<span class="ml-auto size-2 rounded-full bg-night-accent" aria-hidden="true"></span><span class="sr-only">, includes this page</span>@endif
                            </x-slot:trigger>
                            <ul>
                                @foreach ($sideMore as $key => $item)
                                    <li><a href="{{ route($item['route']) }}" class="menu-item" @if ($active === $key) aria-current="page" @endif>{{ $item['label'] }}</a></li>
                                @endforeach
                            </ul>
                        </x-menu>
                    </li>
                @endif
            </ul>
            @endif
        </nav>
        <div class="mx-6 mt-4 mb-6 border-t border-night-line pt-4 text-sm text-night-muted">
            @if ($demoWorld)
                <p class="font-semibold text-on-night">Demo mode</p>
                <p class="mt-1">All people and transactions are fictional.</p>
            @else
                <p class="font-semibold text-on-night" data-honesty-real>{{ \App\Support\HonestyLabels::REAL_TITLE }}</p>
                <p class="mt-1">{{ \App\Support\HonestyLabels::moneyMode() }}: {{ \App\Support\HonestyLabels::NO_REAL_MONEY }}.</p>
            @endif
        </div>
    </aside>

    <div class="pr-[env(safe-area-inset-right)] pl-[env(safe-area-inset-left)] lg:pl-64">
        @if ($inSandbox)
            @include('partials.sandbox-bar')
            {{-- Inside a sandbox the message sits below the bar instead of floating over its text. --}}
            @if (session()->hasAny(['status', 'notice', 'error']))
                <div class="wrap pt-3" data-sandbox-flash><x-flash :floating="false" /></div>
            @endif
        @endif
        {{-- Top bar --}}
        <header class="sticky top-0 z-20 border-b-2 border-frame bg-page">
            <div class="wrap flex min-h-16 items-center justify-between gap-4 py-2.5">
                <div class="flex min-w-0 items-center gap-2 sm:gap-4">
                    <a href="{{ route('home') }}" class="grid min-h-11 min-w-11 place-items-center rounded-lg lg:hidden" aria-label="Local Goods home">
                        <x-logo :mark-only="true" class="h-8 w-auto sm:hidden" />
                        <x-logo class="hidden h-7 w-auto sm:block" />
                    </a>
                    <p class="hidden truncate text-sm font-bold lg:block">{{ $context }}</p>
                    @if ($balance !== null)
                        <p class="text-[0.9375rem] leading-tight font-bold whitespace-nowrap" data-bar-balance><span class="text-sm font-semibold text-muted max-sm:block max-sm:text-xs">Balance </span><span class="tabular">{{ \App\Support\Money::format($balance) }}</span></p>
                    @endif
                </div>
                <div class="flex shrink-0 items-center gap-2 sm:gap-3">
                    @if ($role === \App\Enums\Role::Judge && ! $votingOnly)
                        <x-menu id="view-as-menu" button-class="flex min-h-11 items-center gap-1 rounded-lg border-2 border-primary px-3 py-1.5 text-sm font-bold whitespace-nowrap text-primary hover:bg-primary-tint aria-expanded:bg-primary-tint active:translate-y-px">
                            <x-slot:trigger>View As<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" class="size-4" aria-hidden="true"><path d="M4 6l4 4 4-4"/></svg></x-slot:trigger>
                            <ul>
                                @foreach (\App\Support\ViewAs::ROLES as $option)
                                    <li><a href="{{ route('judge.view-as', $option->value) }}" class="menu-item" @if ($viewAs === $option) aria-current="true" @endif>{{ $option->label() }}</a></li>
                                @endforeach
                                <li class="mt-1 border-t border-line pt-1"><a href="{{ route('judge.view-as') }}" class="menu-item">Back to Judge Home</a></li>
                            </ul>
                        </x-menu>
                    @endif
                    <x-theme-toggle />
                    @if ($user)
                        <x-menu id="account-menu" button-class="flex min-h-11 items-center gap-2 rounded-full border-2 border-edge bg-surface py-1 pr-2 pl-1 text-sm font-bold hover:border-ink aria-expanded:border-ink active:translate-y-px sm:pr-3">
                            <x-slot:trigger>
                                <span class="grid size-8 shrink-0 place-items-center rounded-full bg-accent font-display text-[0.8125rem] font-extrabold text-on-accent" aria-hidden="true">{{ $initials }}</span>
                                <span class="sr-only">Account: </span><span class="max-w-40 truncate max-sm:sr-only">{{ $userName }}</span>
                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" class="size-4 shrink-0" aria-hidden="true"><path d="M4 6l4 4 4-4"/></svg>
                            </x-slot:trigger>
                            <div class="border-b border-line px-3 pt-2 pb-3">
                                <p class="text-xs text-muted">Signed in as</p>
                                <p class="font-semibold break-words">{{ $userName }}</p>
                                <x-badge tone="primary" :wrap="true" class="mt-1"><span class="sr-only">Role: </span>{{ $roleLabel }}@if ($viewAs) · viewing as {{ $viewAs->label() }}@endif</x-badge>
                            </div>
                            <ul class="mt-1">
                                @if ($inSandbox)
                                    @if ($role === \App\Enums\Role::Employee)
                                        <li><a href="{{ route('employee.credits') }}" class="menu-item" @if ($active === 'employee.credits') aria-current="page" @endif>Receiving Credits</a></li>
                                        @if (app(\App\Support\CurrentOrganization::class)->seesDemoTools())
                                            <li><a href="{{ route('employee.demo-tools') }}" class="menu-item" @if ($active === 'demo-tools') aria-current="page" @endif>Demo Tools</a></li>
                                        @endif
                                    @endif
                                    <li>
                                        {{-- Its "are you sure?" dialog sits after the menu: a closed menu hides everything inside it. --}}
                                        <form method="POST" action="{{ route('sandbox.exit') }}" data-busy="Leaving…" id="{{ \App\Support\Confirmations::exitSandbox()->formId() }}-menu">
                                            @csrf
                                            <button type="submit" class="menu-item" data-confirm="{{ \App\Support\Confirmations::exitSandbox()->dialogId() }}-menu">Exit Sandbox</button>
                                        </form>
                                    </li>
                                @else
                                <li><a href="{{ route('account') }}" class="menu-item" @if ($active === 'account') aria-current="page" @endif>Your Account</a></li>
                                @if (! $votingOnly && ($viewAs ?? $role) === \App\Enums\Role::Employee)
                                    <li><a href="{{ route('employee.credits') }}" class="menu-item" @if ($active === 'employee.credits') aria-current="page" @endif>Receiving Credits</a></li>
                                    @if (app(\App\Support\CurrentOrganization::class)->seesDemoTools())
                                        <li><a href="{{ route('employee.demo-tools') }}" class="menu-item" @if ($active === 'demo-tools') aria-current="page" @endif>Demo Tools</a></li>
                                    @endif
                                @endif
                                <li><a href="{{ route('account.data') }}" class="menu-item" @if ($active === 'account.data') aria-current="page" @endif>What We Store About You</a></li>
                                {{-- The login's other organizations (ADR 0047 step 5): hidden with only one. --}}
                                @php
                                    $currentOrganization = app(\App\Support\CurrentOrganization::class);
                                    $inUse = $user->isReadOnly() ? null : $currentOrganization->current($user);
                                    $switchTo = $user->isReadOnly() ? collect() : $currentOrganization->active($user)->reject(fn ($m) => $m->id === $inUse?->id);
                                @endphp
                                @foreach ($switchTo as $m)
                                    <li>
                                        <form method="POST" action="{{ route('choose.store') }}" data-busy="Switching…">
                                            @csrf
                                            <input type="hidden" name="membership_id" value="{{ $m->id }}">
                                            <button type="submit" class="menu-item" data-switch-membership="{{ $m->id }}">Switch to {{ $m->organizationName() }} ({{ $m->roleLabel() }})</button>
                                        </form>
                                    </li>
                                @endforeach
                                <li>
                                    <form method="POST" action="{{ route('logout') }}">
                                        @csrf
                                        <button type="submit" class="menu-item">Log Out</button>
                                    </form>
                                </li>
                                @endif
                            </ul>
                        </x-menu>
                        @if ($inSandbox)
                            @php $exitSandbox = \App\Support\Confirmations::exitSandbox(); @endphp
                            <x-confirm :confirmation="$exitSandbox" :id="$exitSandbox->dialogId().'-menu'" :form="$exitSandbox->formId().'-menu'" />
                        @endif
                    @else
                        <div class="min-w-0 text-right">
                            <p class="truncate text-sm font-semibold">{{ $userName }}</p>
                            <x-badge tone="primary" class="mt-0.5"><span class="sr-only">Role: </span>{{ $roleLabel }}</x-badge>
                        </div>
                    @endif
                </div>
            </div>
        </header>

        <main id="main" tabindex="-1" class="wrap pt-6 pb-8 focus:outline-none lg:pt-10 lg:pb-12">
            <x-print-header :notice="$printNotice" />
            @include('partials.email-verification-banner')
            @if ($viewAs)
                <div role="status" class="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-2xl border-2 border-accent bg-surface px-4 py-3">
                    <p class="font-semibold">You're viewing as {{ $viewAs->label() }}. This is read-only.</p>
                    <a href="{{ route('judge.view-as') }}" class="tap-target text-sm font-semibold text-primary underline underline-offset-4 hover:no-underline">Back to Judge Home</a>
                </div>
            @endif
            {{ $slot }}
        </main>

        {{-- Shown at every width (the sidebar's demo note is desktop-only). On phones it is
             the last thing on the page, with room under it for the tab bar, the Feedback
             button and the home indicator. --}}
        <footer class="wrap pb-[calc(10rem+env(safe-area-inset-bottom))] text-sm text-muted lg:pb-8">
            @if ($demoWorld)
                Demonstration project. All businesses, people and transactions are fictional.
            @else
                <span data-honesty-real>{{ \App\Support\HonestyLabels::realLine() }}</span>
            @endif
            @unless ($inSandbox)
                <a href="{{ route('contact') }}" class="tap-target ml-1 font-semibold text-primary underline underline-offset-4">Contact</a>
            @endunless
            @include('partials.legal-links')
        </footer>
    </div>

    @if ($user && ! $inSandbox)
        <x-feedback-widget />
    @endif

    {{-- Mobile bottom tab bar --}}
    <nav aria-label="App" class="fixed inset-x-0 bottom-0 z-30 border-t-[6px] border-primary bg-night pr-[env(safe-area-inset-right)] pb-[env(safe-area-inset-bottom)] pl-[env(safe-area-inset-left)] lg:hidden">
        <ul class="grid {{ $tabColumns }}">
            @foreach ($tabNav as $key => $item)
                <li>
                    <a href="{{ route($item['route']) }}" @if ($active === $key) aria-current="page" @endif
                       class="flex min-h-15 flex-col items-center gap-1 px-1 pt-2.5 pb-2 text-xs font-bold text-night-muted hover:text-on-night aria-[current=page]:text-night-primary aria-[current=page]:underline aria-[current=page]:decoration-2 aria-[current=page]:underline-offset-4">
                        <span class="relative">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="size-6" aria-hidden="true"><path d="{{ $item['icon'] }}"/></svg>
                            @if ($key === 'feedback' && $unreadFeedback > 0)
                                <span class="tabular absolute -top-1.5 -right-2.5 rounded-full bg-night-accent px-1.5 text-[0.65rem] font-semibold text-night">{{ $unreadFeedback }}<span class="sr-only"> unread</span></span>
                            @endif
                        </span>
                        {{ $item['short'] }}
                    </a>
                </li>
            @endforeach
            @if ($grouped)
                <li>
                    <x-menu id="tab-menu" title="Menu" :modal="true" direction="up" width="w-[min(22rem,calc(100vw-2rem))]" panel-class="max-h-[calc(100dvh-9rem)] overflow-y-auto" button-class="flex min-h-15 w-full flex-col items-center gap-1 px-1 pt-2.5 pb-2 text-xs font-bold text-night-muted hover:text-on-night aria-expanded:text-on-night">
                        <x-slot:trigger>
                            <span class="relative">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" class="size-6" aria-hidden="true"><path d="{{ $menuIcon }}"/></svg>
                                @if ($unreadFeedback > 0)
                                    <span class="tabular absolute -top-1.5 -right-2.5 rounded-full bg-night-accent px-1.5 text-[0.65rem] font-semibold text-night">{{ $unreadFeedback }}<span class="sr-only"> unread feedback</span></span>
                                @endif
                            </span>
                            <span @class(['underline decoration-2 underline-offset-4 text-night-primary' => ($active !== null && ! array_key_exists($active, $tabNav) && array_key_exists($active, $nav))])>Menu</span>
                        </x-slot:trigger>
                        <x-nav-groups :groups="$groups" :active="$active" :unread="$unreadFeedback" variant="sheet" />
                    </x-menu>
                </li>
            @endif
            @if ($tabMore)
                <li>
                    <x-menu id="tab-more" title="More" :modal="true" direction="up" button-class="flex min-h-15 w-full flex-col items-center gap-1 px-1 pt-2.5 pb-2 text-xs font-bold text-night-muted hover:text-on-night aria-expanded:text-on-night">
                        <x-slot:trigger>
                            <span class="relative">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" class="size-6" aria-hidden="true"><path d="{{ $moreIcon }}"/></svg>
                                @if (array_key_exists('feedback', $tabMore) && $unreadFeedback > 0)
                                    <span class="tabular absolute -top-1.5 -right-2.5 rounded-full bg-night-accent px-1.5 text-[0.65rem] font-semibold text-night">{{ $unreadFeedback }}<span class="sr-only"> unread feedback</span></span>
                                @endif
                            </span>
                            <span @class(['underline decoration-2 underline-offset-4 text-night-primary' => ($active !== null && array_key_exists($active, $tabMore))])>More</span>
                            @if (($active !== null && array_key_exists($active, $tabMore)))<span class="sr-only">, includes this page</span>@endif
                        </x-slot:trigger>
                        <ul>
                            @foreach ($tabMore as $key => $item)
                                <li><a href="{{ route($item['route']) }}" class="menu-item" @if ($active === $key) aria-current="page" @endif>{{ $item['label'] }}</a></li>
                            @endforeach
                        </ul>
                    </x-menu>
                </li>
            @endif
        </ul>
    </nav>
    <x-back-to-top />
    <x-staff-session />
</body>
</html>
