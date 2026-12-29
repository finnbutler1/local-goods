@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">{{ $count === 1 ? '1 payment is' : $count.' payments are' }} waiting for a person in {{ $district }}. {{ $count === 1 ? 'It has' : 'The longest has' }} waited {{ $longest }}.</p>
    <p style="margin:0 0 16px;">Until someone decides, the shop isn't owed the money and the employee can't spend those credits. Nothing is approved automatically.</p>
    <p style="margin:0 0 16px;">Review on Fraud Review: <a href="{{ $url }}" style="color:#0b4f8a;">{{ $url }}</a></p>
    <p style="margin:0 0 16px;">We remind you while something is waiting: after 30 minutes, again 4 hours later, then once a day, between 8 AM and 8 PM.</p>
@endsection
