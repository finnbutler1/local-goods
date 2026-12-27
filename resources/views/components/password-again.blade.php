@props(['confirmation', 'form' => null, 'error' => null, 'required' => true])
{{-- "Your password" in the same form as the last step (App\Support\PasswordAgain, ADR 0056).
     Draws nothing when this action doesn't ask. Inside a closed dialog pass :required="false":
     app.js makes it required while the dialog is open. --}}
@if ($confirmation->askPassword)
    @php $id = $confirmation->dialogId().'-password'; @endphp
    <x-field :name="$confirmation->passwordName()" :id="$id" label="Your password" hint="Asked every time for this action." :error="$error" {{ $attributes->class('sm:max-w-md') }}>
        <x-password-input :id="$id" :name="$confirmation->passwordName()" autocomplete="current-password" :form="$form" :required="$required"
                          class="block w-full rounded-xl border-2 border-edge bg-surface px-3 py-3 focus-visible:border-primary" />
    </x-field>
@endif
