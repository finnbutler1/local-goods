@php
    use App\Models\MerchantChangeRequest;
    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-2.5 focus-visible:border-primary';
    $link = 'font-semibold text-primary underline underline-offset-4';
    $when = fn ($time) => $time->setTimezone(config('fraud.timezone'))->format('M j, Y');
    $hidden = 'Hidden from reviewers';
    $sandbox = \App\Services\Sandbox\Sandbox::active();
@endphp
<x-app-shell title="Shop Details" active="dashboard" :context="collect([$merchant->name, $merchant->district?->name])->filter()->implode(' · ')">
<div class="mx-auto max-w-2xl space-y-8">
    <header>
        <x-station-sign as="p">Merchant</x-station-sign>
        <h1 class="page-title">Shop Details</h1>
        <p class="page-lede text-muted">What we have about your shop. If your name or address changes, ask here. Nothing changes until a person approves it.</p>
    </header>

    <x-card as="section" aria-labelledby="now-heading">
        <h2 id="now-heading" class="text-xl font-semibold text-primary">Now</h2>
        <dl class="mt-3 grid gap-x-6 gap-y-2 sm:grid-cols-[max-content_1fr]">
            <dt class="text-muted">Trading name</dt><dd class="font-semibold">{{ $merchant->name }}</dd>
            <dt class="text-muted">Legal name</dt><dd data-legal-name>{{ $readOnly ? $hidden : ($merchant->legal_name ?? 'Not given') }}</dd>
            <dt class="text-muted">License number</dt><dd class="tabular">{{ $readOnly ? $hidden : ($merchant->licence_number ?? 'Not given') }}</dd>
            <dt class="text-muted">Address</dt><dd>{{ $merchant->address ?? 'Not given' }}</dd>
        </dl>
        <p class="mt-4 text-sm text-muted">Your legal name can be a person's name. Only you, your BID and Local Goods see it, never employees or the public.</p>
    </x-card>

    @if ($open && ! $readOnly)
        <x-card as="section" aria-labelledby="open-heading" data-open-change>
            <h2 id="open-heading" class="text-xl font-semibold text-primary">Your request: {{ lcfirst($open->kindLabel()) }}</h2>
            <p class="mt-2">Sent {{ $when($open->created_at) }}. A person at your BID or Local Goods decides. Until then everything stays as it is, and you can keep taking payments.</p>
            <dl class="mt-3 grid gap-x-6 gap-y-2 sm:grid-cols-[max-content_1fr]">
                @foreach ($open->differences() as $label => [$old, $new])
                    <dt class="text-muted">{{ $label }}</dt><dd>{{ $old ?? 'Not given' }} <span aria-hidden="true">→</span><span class="sr-only">changes to</span> <span class="font-semibold">{{ $new }}</span></dd>
                @endforeach
            </dl>
            <form method="POST" data-busy="Withdrawing…" action="{{ route('merchant.details.withdraw', $open) }}" class="mt-4">
                @csrf
                <x-button type="submit" variant="secondary">Withdraw this request</x-button>
            </form>
        </x-card>
    @elseif ($refusal !== null || $readOnly)
        <p class="ledger-note" data-no-changes>{{ $readOnly ? 'Read-only: judges can\'t change a shop.' : ($sandbox ? 'Changing a shop\'s name or address isn\'t part of the sandbox.' : $refusal) }}</p>
    @else
        <x-card as="section" id="change-name" aria-labelledby="name-heading" class="scroll-mt-24">
            <h2 id="name-heading" class="text-xl font-semibold text-primary">Our name changed</h2>
            <p class="mt-2">We check the license again. After the approval, a person at Local Goods looks at your shop, and your payouts wait until then. The money stays owed to you.</p>
            <form method="POST" data-busy="Sending…" action="{{ route('merchant.details.store') }}" class="mt-4 space-y-4">
                @csrf
                <x-error-summary bag="name" :fields="['name' => ['Trading name', 'new-name'], 'legal_name' => ['Legal name', 'new-legal'], 'licence_number' => ['License number', 'name-licence']]" />
                <x-request-key action="shop-change" />
                <input type="hidden" name="kind" value="name">
                <x-field name="name" id="new-name" label="New trading name" hint="The name on your door." :error="$errors->name->first('name') ?: null">
                    <input id="new-name" name="name" type="text" required maxlength="120" autocomplete="organization" value="{{ old('kind') === 'name' ? old('name') : $merchant->name }}" class="{{ $input }}">
                </x-field>
                <x-field name="legal_name" id="new-legal" label="Legal name" hint="The name the business is registered under. It can be the same as before." :error="$errors->name->first('legal_name') ?: null">
                    <input id="new-legal" name="legal_name" type="text" required maxlength="160" autocomplete="off" value="{{ old('kind') === 'name' ? old('legal_name') : $merchant->legal_name }}" class="{{ $input }}">
                </x-field>
                <x-field name="licence_number" id="name-licence" label="DC business license number" hint="On your Basic Business License, usually 12 digits. Never a Social Security number or tax ID." :error="$errors->name->first('licence_number') ?: null">
                    <input id="name-licence" name="licence_number" type="text" required maxlength="30" autocomplete="off" spellcheck="false" value="{{ old('kind') === 'name' ? old('licence_number') : $merchant->licence_number }}" class="{{ $input }}">
                </x-field>
                <x-button type="submit">Ask for the new name</x-button>
            </form>
        </x-card>
        <x-card as="section" id="change-address" aria-labelledby="address-heading" class="scroll-mt-24">
            <h2 id="address-heading" class="text-xl font-semibold text-primary">We moved</h2>
            <p class="mt-2">The new address has to be inside the {{ $merchant->district->name }}. We check that at once, and the license too. The same person's check and wait for payouts follow.</p>
            <form method="POST" data-busy="Checking the address…" action="{{ route('merchant.details.store') }}" class="mt-4 space-y-4">
                @csrf
                <x-error-summary bag="address" :fields="['address' => ['New address', 'new-address'], 'licence_number' => ['License number', 'address-licence']]" />
                <x-request-key action="shop-change" />
                <input type="hidden" name="kind" value="address">
                <x-field name="address" id="new-address" label="New address in DC" hint="Like 1700 K St NW." :error="$errors->address->first('address') ?: null">
                    <input id="new-address" name="address" type="text" required maxlength="200" autocomplete="street-address" value="{{ old('kind') === 'address' ? old('address') : '' }}" class="{{ $input }}">
                </x-field>
                <x-field name="licence_number" id="address-licence" label="DC business license number" hint="A license is for one address, so you may have a new one." :error="$errors->address->first('licence_number') ?: null">
                    <input id="address-licence" name="licence_number" type="text" required maxlength="30" autocomplete="off" spellcheck="false" value="{{ old('kind') === 'address' ? old('licence_number') : $merchant->licence_number }}" class="{{ $input }}">
                </x-field>
                <x-button type="submit">Ask for the new address</x-button>
            </form>
        </x-card>
    @endif

    <section aria-labelledby="owner-heading">
        <h2 id="owner-heading" class="text-xl font-semibold text-primary">A new owner?</h2>
        <p class="mt-2">That isn't a change. The new owner applies as a new shop, and we close this one. What this shop is owed is still paid. <a href="{{ route('contact') }}" class="{{ $link }}">Write to us</a> first.</p>
    </section>

    @if ($past->isNotEmpty() && ! $readOnly)
        <section aria-labelledby="past-heading">
            <h2 id="past-heading" class="text-xl font-semibold text-primary">Earlier requests</h2>
            <ul class="mt-3 space-y-3">
                @foreach ($past as $request)
                    <li data-past-change><span class="font-semibold">{{ $request->kindLabel() }}: {{ lcfirst($request->statusLabel()) }}</span>, {{ $when($request->decided_at) }}.@if ($request->status === MerchantChangeRequest::DECLINED) {{ $request->reason }}@endif</li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
</x-app-shell>
