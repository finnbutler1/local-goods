@extends('mail.layout')

@section('body')
    @if ($kind === 'personal')
        <p style="margin:0 0 16px;">Someone with a Local Goods wallet wants links about their account, such as a password reset, to come to this address. To confirm it, open this link where you're logged in to Local Goods:</p>
    @elseif ($kind === 'move')
        <p style="margin:0 0 16px;">Someone with a Local Goods wallet wants to sign in with this address from now on. To confirm it, open this link where you're logged in to Local Goods:</p>
    @else
        <p style="margin:0 0 16px;">You asked Local Goods to move your sign-in to this address. Open this link and tell us about two recent payments, so we know it's you:</p>
    @endif
    <p style="margin:0 0 16px;overflow-wrap:anywhere;"><a href="{{ $link }}" style="color:#0b4f8a;">{{ $link }}</a></p>
    <p style="margin:0 0 16px;">{{ $kind === 'local_goods' ? 'It works for 14 days. You have three tries.' : 'It works for one hour.' }} If you didn't ask for this, ignore it: nothing changes.</p>
@endsection
