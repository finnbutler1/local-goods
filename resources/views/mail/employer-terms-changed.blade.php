@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">The Local Goods employer terms changed on {{ $termsDate }}. Before {{ $organizationName }} can buy or give credits or invite people again, an HR admin needs to read and accept the new terms.</p>
    <p style="margin:0 0 16px;">Sign in and open your employer dashboard: <a href="{{ $dashboard }}" style="color:#0b4f8a;">{{ $dashboard }}</a></p>
    <p style="margin:0 0 16px;">Stopping, lowering or ending your program works as before, without accepting.</p>
@endsection
