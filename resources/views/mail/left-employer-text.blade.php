@extends('mail.layout-text')

@section('body')
{!! $employerName !!} told us you {{ $building ? 'moved out' : 'no longer work there' }}. Credits you were already given stay yours to spend. You won't get new ones from them.

@if ($building)
We no longer send password links to the address your building invited. While you know your password, log in the way you usually do, open Your account, then Sign-in email, and move your sign-in to another address of your own.

If this is a mistake, tell your building manager.
@else
Your work mailbox may be read by someone else from now on, so we no longer send password links there. Do these soon, while you know your password:

1. Go to Local Goods the way you usually do and log in. Your email and password still work.
2. Open Your account, then Sign-in email, and move your sign-in to an address of your own.
3. If a work computer is still logged in, press "Log out of all other devices" in your wallet.

If this is a mistake, tell your HR team.
@endif
@endsection
