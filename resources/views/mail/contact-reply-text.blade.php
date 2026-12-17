@extends('mail.layout-text')

@section('body')
Hello {!! $name !!},

{!! $body !!}

This is a reply to the message you sent from the Local Goods Contact page on {!! $wroteOn !!}. To answer, reply to this email.
@endsection
