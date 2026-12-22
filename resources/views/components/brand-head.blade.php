{{-- In every layout's <head>: icons (Logo A, docs/brand/transit), theme colors
     and the theme script. The server never sets data-theme, so with no
     JavaScript (or no storage) the page follows the system light/dark setting.
     This applies a choice saved by the header theme control (light, dark or system = follow the device) before the first paint,
     and marks the page as having JavaScript (menus start closed only then). --}}
@if (request()->routeIs('judge-access.*') || auth()->user()?->isReadOnly())
    {{-- The public judge link is on the open web: keep search engines out of what it opens. --}}
    <meta name="robots" content="noindex, nofollow">
@endif
<link rel="icon" href="/favicon.ico" sizes="48x48">
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="icon" href="/favicon-32.png" type="image/png" sizes="32x32">
<link rel="icon" href="/favicon-16.png" type="image/png" sizes="16x16">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<link rel="manifest" href="/site.webmanifest">
<meta name="theme-color" content="#ede8da" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0e1621" media="(prefers-color-scheme: dark)">
{{-- The response's nonce (SecurityHeaders): the enforced Content-Security-Policy runs no other inline script. --}}
<script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
    document.documentElement.classList.add('js');
    try {
        var savedTheme = localStorage.getItem('lg-theme');
        if (savedTheme === 'light' || savedTheme === 'dark') document.documentElement.dataset.theme = savedTheme;
        else savedTheme = 'system';
    } catch (e) { savedTheme = 'system'; }
    document.documentElement.dataset.themeChoice = savedTheme;
</script>