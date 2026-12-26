@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">{{ $intro }}</p>
    @foreach ($sections as $section)
        @if ($section['heading'])
            <h2 style="margin:24px 0 8px;font-size:18px;line-height:1.3;">{{ $section['heading'] }}</h2>
        @endif
        @foreach ($section['lines'] as $line)
            <p style="margin:0 0 8px;">{{ $line }}</p>
        @endforeach
        @if ($section['link'])
            <p style="margin:0 0 16px;"><a href="{{ $section['link'] }}" style="color:#0b4f8a;">{{ $section['link'] }}</a></p>
        @endif
    @endforeach
@endsection
