@extends('mail.layout-text')

@section('body')
{!! $intro !!}
@foreach ($sections as $section)

@if ($section['heading'])
{!! $section['heading'] !!}
@endif
@foreach ($section['lines'] as $line)
{!! $line !!}
@endforeach
@if ($section['link'])
{!! $section['link'] !!}
@endif
@endforeach
@endsection
