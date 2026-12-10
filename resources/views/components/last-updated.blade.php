@props(['page'])

{{-- "Last updated: Month D, YYYY" under a page's h1. The date comes from
     config/localgoods.php (`pages_updated`, one per page; /privacy and /terms
     use `policies_updated`), never from the view. A plain paragraph: not a
     live region, not hidden, and it prints. --}}
@php
    $date = in_array($page, ['privacy', 'terms'], true)
        ? config('localgoods.policies_updated')
        : config("localgoods.pages_updated.{$page}");
    throw_if(blank($date), new \LogicException("No last-updated date for page [{$page}] in config/localgoods.php."));
@endphp
<p {{ $attributes->class('mt-2 text-sm text-muted') }} data-last-updated>Last updated: <time datetime="{{ $date }}">{{ \Illuminate\Support\Carbon::parse($date)->format('F j, Y') }}</time></p>
