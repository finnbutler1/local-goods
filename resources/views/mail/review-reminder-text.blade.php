@extends('mail.layout-text')

@section('body')
{!! $count === 1 ? '1 payment is' : $count.' payments are' !!} waiting for a person in {!! $district !!}. {!! $count === 1 ? 'It has' : 'The longest has' !!} waited {!! $longest !!}.

Until someone decides, the shop isn't owed the money and the employee can't spend those credits. Nothing is approved automatically.

Review on Fraud Review: {!! $url !!}

We remind you while something is waiting: after 30 minutes, again 4 hours later, then once a day, between 8 AM and 8 PM.
@endsection
