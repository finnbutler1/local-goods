@extends('mail.layout-text')

@section('body')
You've been invited to Local Goods as {!! $roleLabel !!} at {!! $organizationName !!}.

Open this link to accept:
{!! $link !!}

It works once, for this email address, until {!! $until !!} Eastern. Opening it from this email also confirms the address is yours.

If you weren't expecting this, you can ignore it: nothing happens unless the link is used.
@endsection
