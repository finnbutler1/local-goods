@extends('mail.layout-text')

@section('body')
Someone applied to join Local Goods with this email address. If that was you, open this link and press the button to confirm the address:

{!! $link !!}

It works for {!! $days !!} days.

If you didn't apply, you can ignore this email. Nothing happens without that button.
@endsection
