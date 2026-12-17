@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">Someone asked to reset the password for the Local Goods account that uses this email address. To choose a new password, open this link:</p>
    <p style="margin:0 0 16px;overflow-wrap:anywhere;"><a href="{{ $link }}" style="color:#0b4f8a;">{{ $link }}</a></p>
    <p style="margin:0 0 16px;">It works once, for {{ $minutes }} minutes. If you didn't ask for this, you can ignore it: your password stays the same.</p>
@endsection
