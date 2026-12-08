@props(['fields' => [], 'bag' => 'default', 'lead' => null, 'prefix' => '', 'others' => false])

{{-- Shown at the top of a form that can come back with validation errors: "Please
     fix N things", one link per field to its control. First child of the <form>.
     `fields` maps an error key to its label (or to [label, control id]); the
     control id defaults to "{prefix}{key}". Only these keys are listed, so a page
     with several forms on one error bag shows each form its own. `others` also
     lists any other key in the bag as plain text. `lead` is a sentence before
     "Please fix", for example "Your message wasn't sent.". The page still moves
     focus to the first invalid field (app.js focusAnswer); this is what it
     falls back to and what a screen reader hears. --}}
@php
    $messages = $errors->getBag($bag)->messages();
    $rows = [];
    foreach ($fields as $key => $field) {
        if (isset($messages[$key])) {
            [$label, $target] = is_array($field) ? $field : [$field, $prefix.$key];
            $rows[] = ['label' => $label, 'target' => $target, 'message' => $messages[$key][0]];
        }
    }
    if ($others) {
        foreach ($messages as $key => $list) {
            if (! array_key_exists($key, $fields)) {
                $rows[] = ['label' => null, 'target' => null, 'message' => $list[0]];
            }
        }
    }
@endphp

@if ($rows !== [])
    <div {{ $attributes->class('rounded-2xl border-2 border-hold bg-hold-bg p-4 text-hold') }} role="alert" data-error-summary data-flash tabindex="-1">
        <p class="font-bold">{{ $lead ? $lead.' ' : '' }}Please fix {{ count($rows) === 1 ? 'this' : 'these '.count($rows).' things' }}:</p>
        <ul class="mt-2 list-disc space-y-1 pl-5">
            @foreach ($rows as $row)
                <li>
                    @if ($row['target'])
                        <a href="#{{ $row['target'] }}" class="font-semibold underline underline-offset-4">{{ $row['label'] }}: {{ $row['message'] }}</a>
                    @else
                        {{ $row['message'] }}
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif
