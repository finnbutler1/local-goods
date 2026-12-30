@extends('mail.layout')

@section('body')
    <p style="margin:0 0 16px;">{{ $employerName }} told us you {{ $building ? 'moved out' : 'no longer work there' }}. Credits you were already given stay yours to spend. You won't get new ones from them.</p>
    @if ($building)
    <p style="margin:0 0 16px;">{{ $canReset ? 'Nothing changes about how you sign in. If you forget your password, you can still reset it by email.' : 'We don\'t send password links to the address your building invited, because nobody confirmed it. While you know your password, log in the way you usually do, open Your account, then Sign-in email, and add an address of your own.' }}</p>
    <p style="margin:0 0 16px;">If this is a mistake, tell your building manager.</p>
    @else
    <p style="margin:0 0 16px;">Your work mailbox may be read by someone else from now on, so we no longer send password links there. Do these soon, while you know your password:</p>
    <ol style="margin:0 0 16px;padding-left:24px;">
        <li style="margin:0 0 8px;">Go to Local Goods the way you usually do and log in. Your email and password still work.</li>
        <li style="margin:0 0 8px;">Open Your account, then Sign-in email, and move your sign-in to an address of your own.</li>
        <li style="margin:0 0 8px;">If a work computer is still logged in, press “Log out of all other devices” in your wallet.</li>
    </ol>
    <p style="margin:0 0 16px;">If this is a mistake, tell your HR team.</p>
    @endif
@endsection
