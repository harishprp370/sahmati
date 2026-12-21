@extends('layout')

@section('content')
    <div class="card">
        <h1>Web components</h1>
        <p class="muted">The same screens built from <code>@sahmati/widgets</code>, which talk to <code>Route::sahmatiApi()</code>. A React or Vue front end would use them the same way.</p>
    </div>

    @auth
        <sahmati-privacy-centre api="/api/privacy"></sahmati-privacy-centre>
    @else
        <div class="card">Sign up first to see your settings. The banner below works for guests too.</div>
    @endauth

    <div class="card">
        <button type="button" class="secondary" onclick="document.querySelector('sahmati-banner').open()">Privacy choices</button>
    </div>

    {{-- The Blade banner in the layout is turned off on this page; this is the web-component version. --}}
    <sahmati-banner api="/api/privacy"></sahmati-banner>

    {{-- Built file from packages/widgets (npm run build), copied to public/vendor/sahmati/. In a real app: npm i @sahmati/widgets. --}}
    <script src="/vendor/sahmati/sahmati-widgets.js" defer></script>
@endsection
