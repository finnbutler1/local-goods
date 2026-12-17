{{--
    The employer sign-up fields (ADR 0047 step 8), shared by /employers/apply and the sandbox form.
    $districts: the districts to choose from (null = the sandbox, which uses its own district).
    $askEmail: whether to ask for a work email (the sandbox makes a @sandbox.invalid one).
--}}
@php
    use App\Http\Controllers\Employers\ApplyController as EmployerApply;
    use App\Services\Employers\EmployerTerms;

    $input = 'block w-full rounded-xl border-2 border-edge bg-surface px-3 py-2.5 focus-visible:border-primary';
    $link = 'font-semibold text-primary underline decoration-primary decoration-2 underline-offset-4 hover:decoration-primary-hover';
@endphp
<x-field name="organization_name" id="employer-organization_name" label="Organization name" hint="As your staff would know it.">
    <input id="employer-organization_name" name="organization_name" type="text" required maxlength="120" autocomplete="organization" value="{{ old('organization_name') }}" class="{{ $input }}">
</x-field>
@if ($districts !== null)
    <x-field name="district_id" id="employer-district_id" label="District" hint="The business improvement district your office is in. Only districts open to sign-up are listed.">
        <select id="employer-district_id" name="district_id" required class="{{ $input }}">
            <option value="">Choose one</option>
            @foreach ($districts as $d)
                <option value="{{ $d->id }}" @selected((string) old('district_id') === (string) $d->id)>{{ $d->name }}</option>
            @endforeach
        </select>
    </x-field>
@endif
<x-field name="office_address" id="employer-office_address" label="Office address in DC" hint="Where your employees work, like 1700 K St NW. It must be inside the district; we check it with DC's Master Address Repository before anything is saved.">
    <input id="employer-office_address" name="office_address" type="text" required maxlength="200" autocomplete="street-address" value="{{ old('office_address') }}" class="{{ $input }}">
</x-field>
<x-field name="headcount" id="employer-headcount" label="About how many people work there?" hint="A rough number is fine.">
    <input id="employer-headcount" name="headcount" type="number" inputmode="numeric" min="1" max="{{ EmployerApply::MAX_HEADCOUNT }}" required value="{{ old('headcount') }}" class="{{ $input }}">
</x-field>
<x-field name="contact_name" id="employer-contact_name" label="Your full name" hint="You are the person attesting that you can act for this organization.">
    <input id="employer-contact_name" name="contact_name" type="text" required maxlength="120" autocomplete="name" value="{{ old('contact_name') }}" class="{{ $input }}">
</x-field>
<x-field name="contact_title" id="employer-contact_title" label="Your job title" hint="Like HR Director.">
    <input id="employer-contact_title" name="contact_title" type="text" required maxlength="120" autocomplete="organization-title" value="{{ old('contact_title') }}" class="{{ $input }}">
</x-field>
@if ($askEmail)
    <x-field name="contact_email" id="employer-contact_email" label="Work email" :hint="\App\Support\EmailDelivery::active() ? 'Your HR admin sign-in, if approved. We email you the invite or the decision.' : 'Your HR admin sign-in, if approved. We send no email.'">
        <input id="employer-contact_email" name="contact_email" type="email" required maxlength="254" autocomplete="email" value="{{ old('contact_email') }}" class="{{ $input }}">
    </x-field>
@endif

{{-- Honeypot: hidden from people and screen readers; only a bot fills it in. --}}
<div class="absolute -left-[10000px] h-px w-px overflow-hidden" aria-hidden="true">
    <label for="employer-{{ EmployerApply::HONEYPOT }}">Leave this empty</label>
    <input id="employer-{{ EmployerApply::HONEYPOT }}" name="{{ EmployerApply::HONEYPOT }}" type="text" tabindex="-1" autocomplete="off" value="">
</div>

<section aria-labelledby="employer-terms-heading" class="rule-heavy bg-band px-5 pb-4 text-sm" data-employer-signup-disclosure>
    <h3 id="employer-terms-heading" class="text-base font-bold">Before you send it</h3>
    <ul class="mt-2 [&>li]:border-b [&>li]:border-line [&>li]:py-2 [&>li:last-child]:border-b-0">
        <li data-bid-sees>{{ EmployerApply::BID_SEES }} They see the same figures as on their impact page: no employee names.</li>
        <li>We store what you type here: organization, district, office address, headcount, your name, job title and email, and when you ticked the two boxes below.</li>
        <li>The office address is checked with DC GIS, the District's public address service. No AI is asked anything about your application.</li>
        <li>A person decides: the district's BID, or Local Goods. If approved, you set up your sign-in from your status link, then an HR admin accepts the employer terms before buying or giving any credits.</li>
        <li>Employer terms version {{ EmployerTerms::version() }}: read them in the <a href="{{ route('terms') }}#employers" class="{{ $link }}">Terms</a>.</li>
    </ul>
</section>

@foreach (['prototype' => EmployerApply::PROTOTYPE_ACK, 'authority' => EmployerApply::AUTHORITY_ACK] as $box => $text)
    <div>
        <label class="flex min-h-11 items-center gap-3 font-semibold">
            <input id="employer-{{ $box }}" type="checkbox" name="{{ $box }}" value="1" required class="size-5 accent-primary" @checked(old($box))
                   @error($box) aria-invalid="true" aria-describedby="employer-{{ $box }}-error" @enderror>
            {{ $text }}
        </label>
        @error($box)<p id="employer-{{ $box }}-error" class="mt-1 flex items-center gap-1.5 text-sm font-semibold text-hold"><span aria-hidden="true">⚑</span>{{ $message }}</p>@enderror
    </div>
@endforeach
