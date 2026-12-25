@props(['action'])
{{-- The form's one-time key (ADR 0052): fresh every time the form is shown, never old().
     Put it right after @csrf; the route goes in FormSubmissions::ROUTES. autocomplete="off"
     stops a browser from putting a used key back into a new form after a reload. --}}
<input type="hidden" name="{{ \App\Services\Forms\FormKey::FIELD }}" value="{{ \App\Services\Forms\FormKey::make($action) }}" autocomplete="off">
@if (session(\App\Services\Forms\PublicForms::SHOWN_AGAIN))
<input type="hidden" name="{{ \App\Services\Forms\PublicForms::SHOWN_AGAIN }}" value="1">
@endif
