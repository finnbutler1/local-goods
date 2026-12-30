@extends('mail.layout')

@section('body')
    @foreach ($sentences as $sentence)
        <p style="margin:0 0 16px;">{{ $sentence }}</p>
    @endforeach
@endsection
