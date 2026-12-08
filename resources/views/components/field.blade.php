@props(['name', 'label', 'id' => null, 'hint' => null, 'error' => null])

{{-- Label, hint and error around one form control passed in the slot. The control
     needs only id="{id}": App\Support\FieldControl sets its aria-invalid and
     aria-describedby ("{id}-hint", "{id}-error") from the hint and error here.
     Pass :error="false" to draw your own message and wire the control by hand. --}}
@php
    $id ??= $name;
    $error ??= $errors->first($name) ?: null;
    $control = $error === false ? (string) $slot : \App\Support\FieldControl::apply((string) $slot, $id, (bool) $hint, $error ?: null);
@endphp

<div {{ $attributes->class('space-y-1.5') }}>
    <label for="{{ $id }}" class="block font-bold text-ink">{{ $label }}</label>
    {!! $control !!}
    @if ($hint)
        <p id="{{ $id }}-hint" class="text-sm text-muted">{{ $hint }}</p>
    @endif
    @if ($error)
        <p id="{{ $id }}-error" class="flex items-center gap-1.5 text-sm font-semibold text-hold">
            <span aria-hidden="true">⚑</span>{{ $error }}
        </p>
    @endif
</div>
