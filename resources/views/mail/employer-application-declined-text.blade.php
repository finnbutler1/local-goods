@extends('mail.layout-text')

@section('body')
The business improvement district has declined the employer application for {!! $organizationName !!}.

To see the reason, open the status link you saved when you applied. If you no longer have it, start from the status page: {!! $statusPage !!}
@endsection
