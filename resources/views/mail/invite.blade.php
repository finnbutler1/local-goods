@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">You've been invited to Local Goods as {{ $roleLabel }} at {{ $organizationName }}.</p>
    <p style="margin:0 0 8px;">Open this link to accept:</p>
    <p style="margin:0 0 16px;overflow-wrap:anywhere;"><a href="{{ $link }}" style="color:#0b4f8a;">{{ $link }}</a></p>
    <p style="margin:0 0 16px;">It works once, for this email address, until {{ $until }} Eastern. Opening it from this email also confirms the address is yours.</p>
    <p style="margin:0 0 16px;">If you weren't expecting this, you can ignore it: nothing happens unless the link is used.</p>
@endsection
