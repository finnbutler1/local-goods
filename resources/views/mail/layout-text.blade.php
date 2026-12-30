{{-- Plain-text version of every Local Goods email. Plain text, so nothing here is HTML-escaped. --}}
Local Goods

{!! $subjectLine !!}

@yield('body')

--
{!! $footerLine !!}
@if ($unsubscribeUrl)
Turn off emails about "{!! $category->label() !!}": {!! $unsubscribeUrl !!}
You will still get invite links, password reset links and replies to messages you sent us.
@endif
Local Goods{!! $links ? ' · '.config('app.url') : '' !!} · Reply to this email to reach us.
