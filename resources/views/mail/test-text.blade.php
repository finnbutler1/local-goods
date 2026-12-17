@extends('mail.layout-text')

@section('body')
This is a test email from Local Goods, sent at {!! $sentAt !!} Eastern.

If it reached you, sending through Amazon SES works. Nothing else was sent.
@endsection
