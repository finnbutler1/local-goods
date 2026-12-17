@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">The business improvement district has {{ $approved ? 'approved' : 'declined' }} the application for {{ $businessName }}.</p>
    <p style="margin:0 0 16px;">To see {{ $approved ? 'the next step' : 'the reason' }}, open the status link you saved when you applied. If you no longer have it, start from the status page: <a href="{{ $statusPage }}" style="color:#0b4f8a;">{{ $statusPage }}</a></p>
@endsection
