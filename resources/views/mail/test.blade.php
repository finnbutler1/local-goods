@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">This is a test email from Local Goods, sent at {{ $sentAt }} Eastern.</p>
    <p style="margin:0 0 16px;">If it reached you, sending through Amazon SES works. Nothing else was sent.</p>
@endsection
