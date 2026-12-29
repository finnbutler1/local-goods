{{-- The questions a shop answers (ADR 0058): the public form, a correction, and the sandbox's form.
     $typed: answers to fill in when nothing was typed yet. $contact: false in a sandbox, which asks for no contact details. --}}
@php
    use App\Models\MerchantApplication;
    use App\Services\Districts\ApplicantAnswers;
    use App\Services\Districts\SignedStatement;

    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-2.5 focus-visible:border-primary';
    $contact ??= true;
    $value = fn (string $key) => old($key, $typed[$key] ?? '');
    // A box that was unticked and sent again stays unticked: only an untouched form shows the earlier answer.
    $ticked = fn (string $key) => (string) (session()->hasOldInput() ? old($key) : ($typed[$key] ?? '')) === '1';
    $box = 'flex min-h-11 items-center gap-3';
    $part = 'mt-2 border-t-2 border-line pt-6 text-lg font-bold text-ink';
@endphp

<h3 class="{{ $part }} !mt-0 !border-t-0 !pt-0">The shop</h3>
<x-field name="business_name" id="apply-business_name" label="Trading name" hint="The name on your door.">
    <input id="apply-business_name" name="business_name" type="text" required maxlength="120" autocomplete="organization" value="{{ $value('business_name') }}" class="{{ $input }}">
</x-field>
<div>
    <x-field name="legal_name" id="apply-legal_name" label="Legal name" hint="The name the business is registered under, like Kettle & Crumb LLC.">
        <input id="apply-legal_name" name="legal_name" type="text" maxlength="160" autocomplete="off" value="{{ $value('legal_name') }}" class="{{ $input }}">
    </x-field>
    <label class="{{ $box }} mt-1"><input id="apply-same_name" type="checkbox" name="same_name" value="1" class="size-5 accent-primary" @checked($ticked('same_name'))> Same as the trading name</label>
</div>
@if ($contact)
    <div>
        <x-field name="licence_number" id="apply-licence_number" label="DC business license number" hint="On your Basic Business License, usually 12 digits. We look it up in DC's public records.">
            <input id="apply-licence_number" name="licence_number" type="text" maxlength="30" autocomplete="off" autocapitalize="characters" spellcheck="false" value="{{ $value('licence_number') }}" class="{{ $input }}">
        </x-field>
        <label class="{{ $box }} mt-1"><input id="apply-no_licence" type="checkbox" name="no_licence" value="1" class="size-5 accent-primary" @checked($ticked('no_licence'))> I don't have it with me</label>
    </div>
@endif
<x-field name="address" id="apply-address" label="Shop address in DC" :hint="$addressHint ?? 'Like 1700 K St NW. We check it against DC\'s Master Address Repository.'">
    <input id="apply-address" name="address" type="text" required maxlength="200" autocomplete="street-address" value="{{ $value('address') }}" class="{{ $input }}">
</x-field>
<x-field name="category" id="apply-category" label="Category" hint="The closest fit.">
    <select id="apply-category" name="category" required class="{{ $input }}">
        <option value="">Choose one</option>
        @foreach (MerchantApplication::CATEGORIES as $key => $label)
            <option value="{{ $key }}" @selected($value('category') === $key)>{{ $label }}</option>
        @endforeach
    </select>
</x-field>

@if ($contact)
    <h3 class="{{ $part }}">You</h3>
    <x-field name="applicant_name" id="apply-applicant_name" label="Your name" hint="The person signing below. Only the people who review your application see it.">
        <input id="apply-applicant_name" name="applicant_name" type="text" required maxlength="120" autocomplete="name" value="{{ $value('applicant_name') }}" class="{{ $input }}">
    </x-field>
    @include('apply.partials.choice', ['name' => 'applicant_role', 'legend' => 'Your role', 'options' => ApplicantAnswers::ROLES])
    <x-field name="contact_email" id="apply-contact_email" label="Business email" :hint="\App\Support\EmailDelivery::active() ? 'We send a link to confirm it, and email you when there is a decision. It becomes your sign-in if you are approved.' : 'It becomes your sign-in if you are approved. We send no email.'">
        <input id="apply-contact_email" name="contact_email" type="email" required maxlength="254" autocomplete="email" inputmode="email" value="{{ $value('contact_email') }}" class="{{ $input }}">
    </x-field>
    <x-field name="phone" id="apply-phone" label="Business phone" hint="A US number with its area code. We only use it for questions about this application.">
        <input id="apply-phone" name="phone" type="tel" required maxlength="30" autocomplete="tel" inputmode="tel" value="{{ $value('phone') }}" class="{{ $input }}">
    </x-field>
@endif

<h3 class="{{ $part }}">Is it independent?</h3>
<p class="-mt-3 text-sm text-muted">Local Goods is only for independent shops: five or fewer locations, not a franchise, owned in the DC area, and not controlled by an outside company.</p>
<x-field name="location_count" id="apply-location_count" label="How many locations are there?" hint="Count this one and every sister brand.">
    <input id="apply-location_count" name="location_count" type="text" required maxlength="3" autocomplete="off" inputmode="numeric" value="{{ $value('location_count') }}" class="{{ $input }} max-w-32">
</x-field>
@foreach (ApplicantAnswers::YES_NO as $name => $question)
    @include('apply.partials.choice', ['name' => $name, 'legend' => $question, 'options' => ['1' => 'Yes', '0' => 'No']])
@endforeach
<x-field name="independence_answer" id="apply-independence_answer" label="Anything else we should know? (optional)" hint="Up to 1,000 characters. Please don't enter Social Security numbers, tax IDs or bank details anywhere on this form.">
    <textarea id="apply-independence_answer" name="independence_answer" rows="3" maxlength="1000" class="{{ $input }}">{{ $value('independence_answer') }}</textarea>
</x-field>

<h3 class="{{ $part }}">Sign</h3>
<div>
    <label class="{{ $box }} font-semibold">
        <input id="apply-statement" type="checkbox" name="statement" value="1" required class="size-5 shrink-0 accent-primary"
               aria-describedby="apply-statement-hint{{ $errors->has('statement') ? ' apply-statement-error' : '' }}" @error('statement') aria-invalid="true" @enderror>
        {{ SignedStatement::current() }}
    </label>
    <p id="apply-statement-hint" class="mt-1 text-sm text-muted">Ticking this signs it. We keep your name, your role, the time and these exact answers.</p>
    @error('statement')<p id="apply-statement-error" class="mt-1 flex items-center gap-1.5 text-sm font-semibold text-hold"><span aria-hidden="true">⚑</span>{{ $message }}</p>@enderror
</div>
