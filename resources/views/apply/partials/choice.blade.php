{{-- One question with a few answers to pick from, as large radio rows. $value comes from fields.blade.php. --}}
<fieldset @error($name) aria-describedby="apply-{{ $name }}-error" @enderror>
    <legend class="font-bold text-ink">{{ $legend }}</legend>
    <div class="mt-1 flex flex-wrap gap-x-8">
        @foreach ($options as $key => $label)
            <label class="flex min-h-11 min-w-20 items-center gap-3">
                <input id="{{ $loop->first ? 'apply-'.$name : 'apply-'.$name.'-'.$key }}" type="radio" name="{{ $name }}" value="{{ $key }}" required class="size-5 accent-primary"
                       @checked((string) $value($name) === (string) $key) @error($name) aria-invalid="true" aria-describedby="apply-{{ $name }}-error" @enderror>
                {{ $label }}
            </label>
        @endforeach
    </div>
    @error($name)<p id="apply-{{ $name }}-error" class="mt-1 flex items-center gap-1.5 text-sm font-semibold text-hold"><span aria-hidden="true">⚑</span>{{ $message }}</p>@enderror
</fieldset>
