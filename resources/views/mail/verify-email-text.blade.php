@extends('mail.layout-text')

@section('body')
You have a new Local Goods account. Confirm that this email address is yours by opening this link while signed in:

{!! $link !!}

It works for {!! $minutes !!} minutes. Until then you can look around, but not buy or give credits, invite people, accept the employer terms or set up payouts.

If you didn't make a Local Goods account, you can ignore this email.
@endsection
