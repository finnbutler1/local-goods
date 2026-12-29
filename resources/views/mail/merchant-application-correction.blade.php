@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">The person reviewing your application to join Local Goods needs you to correct something before they can decide.</p>
    <p style="margin:0 0 16px;">To see what, open the status link you saved when you applied. If you no longer have it, start from the status page: <a href="{{ $statusPage }}" style="color:#0b4f8a;">{{ $statusPage }}</a></p>
@endsection
