@extends('mail.layout-text')

@section('body')
A payment {!! $forShop ? 'to your shop' : 'you made' !!} on {!! $day !!} has been decided. Open your {!! $forShop ? 'sales' : 'wallet' !!} to see it: {!! $url !!}
@endsection
