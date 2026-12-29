@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">Someone applied to join Local Goods with this email address. If that was you, open this link and press the button to confirm the address:</p>
    <p style="margin:0 0 16px;overflow-wrap:anywhere;"><a href="{{ $link }}" style="color:#0b4f8a;">{{ $link }}</a></p>
    <p style="margin:0 0 16px;">It works for {{ $days }} days.</p>
    <p style="margin:0 0 16px;">If you didn't apply, you can ignore this email. Nothing happens without that button.</p>
@endsection
