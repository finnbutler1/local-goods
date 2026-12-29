@extends('mail.layout-text')

@section('body')
The person reviewing your application to join Local Goods needs you to correct something before they can decide.

To see what, open the status link you saved when you applied. If you no longer have it, start from the status page: {!! $statusPage !!}
@endsection
