@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">You have a new Local Goods account. Confirm that this email address is yours by opening this link while signed in:</p>
    <p style="margin:0 0 16px;overflow-wrap:anywhere;"><a href="{{ $link }}" style="color:#0b4f8a;">{{ $link }}</a></p>
    <p style="margin:0 0 16px;">It works for {{ $minutes }} minutes. Until then you can look around, but not buy or give credits, invite people, accept the employer terms or set up payouts.</p>
    <p style="margin:0 0 16px;">If you didn't make a Local Goods account, you can ignore this email.</p>
@endsection
