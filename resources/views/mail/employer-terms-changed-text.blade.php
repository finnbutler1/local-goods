@extends('mail.layout-text')

@section('body')
The Local Goods employer terms changed on {!! $termsDate !!}. Before {!! $organizationName !!} can buy or give credits or invite people again, an HR admin needs to read and accept the new terms.

Sign in and open your employer dashboard: {!! $dashboard !!}

Stopping, lowering or ending your program works as before, without accepting.
@endsection
