@extends('mail.layout-text')

@section('body')
{!! implode("\n\n", $sentences) !!}
@endsection
