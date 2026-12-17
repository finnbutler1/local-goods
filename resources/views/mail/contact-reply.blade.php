@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">Hello {{ $name }},</p>
    <p style="margin:0 0 16px;white-space:pre-line;">{{ $body }}</p>
    <p style="margin:0 0 16px;color:#3d3d3d;">This is a reply to the message you sent from the Local Goods Contact page on {{ $wroteOn }}. To answer, reply to this email.</p>
@endsection
