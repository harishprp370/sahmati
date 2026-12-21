@extends('layout')

@section('content')
<div class="card">
    <h1>Staff: rights requests</h1>
    <table>
        <tr><th>Who</th><th>Type</th><th>Status</th><th>Due</th><th>Response</th><th></th></tr>
        @forelse ($requests as $r)
            <tr>
                <td>{{ $r->principal_type }} #{{ $r->principal_id }}</td>
                <td>{{ $r->type }}</td>
                <td><span class="pill">{{ $r->status }}</span></td>
                <td>{{ $r->due_at->toFormattedDayDateString() }}</td>
                <td class="muted">
                    @if ($r->response && isset($r->response['holds'])) Kept under hold: {{ collect($r->response['holds'])->pluck('kind')->join(', ') }} @endif
                    @if ($r->response && isset($r->response['erased'])) Erased: {{ implode(', ', $r->response['erased']) ?: 'nothing' }} @endif
                    @if ($r->rejected_reason) Rejected: {{ $r->rejected_reason }} @endif
                </td>
                <td class="row">
                    @unless ($r->isClosed())
                        <form class="inline" method="post" action="/admin/requests/{{ $r->id }}/complete">@csrf<button>Complete</button></form>
                        <form class="inline" method="post" action="/admin/requests/{{ $r->id }}/reject">@csrf<button class="danger">Reject</button></form>
                    @endunless
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">No requests.</td></tr>
        @endforelse
    </table>
    <p class="muted">Completing an erasure anonymises what isn't held. Account records stay for a year under Rule 8(3), so you'll see a hold listed.</p>
</div>

<div class="card">
    <h2>Breaches</h2>
    <form method="post" action="/admin/breaches" class="row">
        @csrf
        <select name="kind" style="width:auto">
            <option>confidentiality</option><option>integrity</option><option>availability</option>
        </select>
        <input type="text" name="description" placeholder="What happened" required style="flex:1">
        <button class="danger">Record breach</button>
    </form>
    <table style="margin-top:12px">
        <tr><th>Aware at</th><th>Kind</th><th>Description</th><th>Board report due</th><th>Status</th></tr>
        @forelse ($breaches as $b)
            <tr><td>{{ $b->aware_at }}</td><td>{{ $b->kind }}</td><td>{{ $b->description }}</td><td>{{ $b->report_due_at }}</td><td><span class="pill">{{ $b->status }}</span></td></tr>
        @empty
            <tr><td colspan="5" class="muted">None recorded.</td></tr>
        @endforelse
    </table>
</div>
@endsection
