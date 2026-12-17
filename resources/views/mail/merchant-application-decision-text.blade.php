@extends('mail.layout-text')

@section('body')
The business improvement district has {!! $approved ? 'approved' : 'declined' !!} the application for {!! $businessName !!}.

To see {!! $approved ? 'the next step' : 'the reason' !!}, open the status link you saved when you applied. If you no longer have it, start from the status page: {!! $statusPage !!}
@endsection
