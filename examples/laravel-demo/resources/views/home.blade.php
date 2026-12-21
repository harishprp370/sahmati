@extends('layout')

@section('content')
<div class="card">
    <h1>Create an account</h1>
    @if (! $notice)
        <p class="flash error">No notice is published yet. Run <code>php artisan db:seed</code>.</p>
    @else
        <h2>Privacy notice (version {{ $notice->version }})</h2>
        <div class="notice">{{ $notice->body }}</div>

        <form method="post" action="/signup" style="margin-top:16px">
            @csrf
            <label for="name">Name</label>
            <input type="text" id="name" name="name" value="{{ old('name') }}" required>
            <label for="email">Email</label>
            <input type="email" id="email" name="email" value="{{ old('email') }}" required>
            <label for="phone">Phone (stored encrypted)</label>
            <input type="text" id="phone" name="phone" value="{{ old('phone') }}">

            <label>Optional uses: nothing is pre-ticked (s.6(1))</label>
            @foreach ($purposes as $key => $p)
                <div><label style="font-weight:400"><input type="checkbox" name="consents[]" value="{{ $key }}"> <strong>{{ $p['name'] }}</strong>: {{ $p['description'] }}</label></div>
            @endforeach

            <label style="font-weight:400"><input type="checkbox" name="is_child" value="1"> I am under 18</label>
            @if ($errors->any()) <p class="flash error">{{ $errors->first() }}</p> @endif
            <p><button>Create account</button></p>
        </form>
    @endif
</div>

@if ($users->isNotEmpty())
<div class="card">
    <h2>Switch to an existing demo user</h2>
    @foreach ($users as $u)
        <a href="/as/{{ $u->id }}">{{ $u->name }}</a>@if (! $loop->last) · @endif
    @endforeach
</div>
@endif
@endsection
