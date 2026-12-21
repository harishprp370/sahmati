@extends('layout')

@section('content')
<div class="card">
    <h1>My privacy</h1>
    <p class="muted">Name: {{ $user->name }} · Email: {{ $user->email }} · Phone: {{ $user->masked('phone') ?? 'none' }}
        @if ($isChild) · <span class="pill no">child account</span> @endif</p>
</div>

<div class="card">
    <h2>Consents</h2>
    <table>
        <tr><th>Purpose</th><th>Status</th><th>Allowed now</th><th></th></tr>
        @foreach ($consents as $key => $c)
            <tr>
                <td><strong>{{ $c['purpose']['name'] }}</strong><br><span class="muted">{{ $c['purpose']['description'] }}</span></td>
                <td><span class="pill">{{ $c['state'] }}</span></td>
                <td><span class="pill {{ $c['allowed'] ? 'ok' : 'no' }}">{{ $c['allowed'] ? 'yes' : 'no' }}</span></td>
                <td>
                    <form class="inline" method="post" action="/privacy/consents/{{ $key }}">
                        @csrf
                        @if ($c['state'] === 'granted')
                            <input type="hidden" name="action" value="withdraw"><button class="secondary">Withdraw</button>
                        @else
                            <input type="hidden" name="action" value="grant"><button>Give consent</button>
                        @endif
                    </form>
                </td>
            </tr>
        @endforeach
    </table>
    <p class="muted">Withdrawing is one click, as easy as giving consent (s.6(4)). Try <a href="/newsletter">/newsletter</a>: it needs marketing consent.</p>
</div>

<div class="card">
    <h2>Make a request</h2>
    <form method="post" action="/privacy/requests" class="row">
        @csrf
        <select name="type" style="width:auto">
            <option value="access">Get a copy of my data</option>
            <option value="correction">Correct my data</option>
            <option value="erasure">Erase my data</option>
            <option value="grievance">Raise a grievance</option>
        </select>
        <input type="text" name="message" placeholder="Details (optional)" style="flex:1">
        <button>Send</button>
    </form>

    @if ($requests->isNotEmpty())
        <table style="margin-top:12px">
            <tr><th>Type</th><th>Status</th><th>Due</th><th></th></tr>
            @foreach ($requests as $r)
                <tr>
                    <td>{{ $r->type }}</td>
                    <td><span class="pill">{{ $r->status }}</span></td>
                    <td>{{ $r->due_at->toFormattedDayDateString() }}</td>
                    <td>@if ($r->type === 'access' && $r->status === 'completed')<a href="/privacy/requests/{{ $r->id }}/download">Download JSON</a>@endif</td>
                </tr>
            @endforeach
        </table>
    @endif
</div>

<div class="card">
    <h2>Consent history (proof, s.6(10))</h2>
    <table>
        <tr><th>When</th><th>Purpose</th><th>Action</th><th>Notice</th><th>Source</th></tr>
        @forelse ($history as $h)
            <tr><td>{{ $h->at }}</td><td>{{ $h->purpose_key }}</td><td>{{ $h->action }}</td><td class="muted">{{ \Illuminate\Support\Str::limit($h->notice_id, 10) }}</td><td>{{ $h->source }}</td></tr>
        @empty
            <tr><td colspan="5" class="muted">No records yet.</td></tr>
        @endforelse
    </table>
</div>
@endsection
