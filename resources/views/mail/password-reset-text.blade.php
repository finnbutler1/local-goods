@extends('mail.layout-text')

@section('body')
Someone asked to reset the password for the Local Goods account that uses this email address. To choose a new password, open this link:

{!! $link !!}

It works once, for {!! $minutes !!} minutes. If you didn't ask for this, you can ignore it: your password stays the same.
@endsection
