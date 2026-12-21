@extends('layout')

@section('content')
<div class="card">
    <h1>Newsletter</h1>
    <p>You can see this page because you consented to <strong>Newsletter and offers</strong>.</p>
    <p class="muted">The route uses <code>->middleware('sahmati.consent:marketing')</code>. Withdraw on <a href="/privacy">My privacy</a> and this page returns 403.</p>
</div>
@endsection
