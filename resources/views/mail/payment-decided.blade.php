@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">A payment {{ $forShop ? 'to your shop' : 'you made' }} on {{ $day }} has been decided. Open your {{ $forShop ? 'sales' : 'wallet' }} to see it: <a href="{{ $url }}" style="color:#0b4f8a;">{{ $url }}</a></p>
@endsection
