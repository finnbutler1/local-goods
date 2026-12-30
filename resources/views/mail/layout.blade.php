{{-- Every Local Goods email (ADR 0047 step 10): simple HTML, no images, no tracking, links written out. --}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>{{ $subjectLine }}</title>
</head>
<body style="margin:0;padding:24px 16px;background:#ffffff;color:#1a1a1a;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;">
    <div style="max-width:560px;margin:0 auto;">
        <p style="margin:0 0 16px;font-weight:bold;font-size:18px;">Local Goods</p>
        <h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;">{{ $subjectLine }}</h1>
        @yield('body')
        <hr style="margin:32px 0 16px;border:0;border-top:1px solid #8a8a8a;">
        <p style="margin:0 0 8px;font-size:14px;color:#3d3d3d;">{{ $footerLine }}</p>
        @if ($unsubscribeUrl)
            <p style="margin:0 0 8px;font-size:14px;color:#3d3d3d;">You can turn off emails about “{{ $category->label() }}”: <a href="{{ $unsubscribeUrl }}" style="color:#0b4f8a;">unsubscribe</a>. You will still get invite links, password reset links and replies to messages you sent us.</p>
        @endif
        <p style="margin:0;font-size:14px;color:#3d3d3d;">Local Goods @if ($links)· <a href="{{ config('app.url') }}" style="color:#0b4f8a;">{{ config('app.url') }}</a> @endif· Reply to this email to reach us.</p>
    </div>
</body>
</html>
