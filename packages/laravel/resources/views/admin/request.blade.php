@extends(config('sahmati.ui.layout') ?? 'sahmati::layout')
@section('title', 'Request')
@section('content')
@include('sahmati::partials.styles')
@php($r = $request)
<div class="sahmati"><div class="s-wrap">
    @include('sahmati::admin.nav')
    @include('sahmati::partials.flash')
    <div class="s-card">
        <h1>{{ ucfirst($r->type) }} request</h1>
        <p class="s-muted">{{ class_basename($r->principal_type) }} #{{ $r->principal_id }} · opened {{ $r->created_at->toDayDateTimeString() }} · due {{ $r->due_at->toFormattedDateString() }} · identity checked by: {{ $r->identity_method }}</p>
        <p><span class="s-pill">{{ str_replace('_', ' ', $r->status) }}</span></p>
        @if (! empty($r->progress['failed_at']))
            <p role="alert"><span class="s-pill s-no">Erasure stopped</span> Every retry failed ({{ $r->progress['failed_error'] ?? 'unknown error' }}). The person stays restricted. Fix the source, then press Complete to run the failed parts again.</p>
        @endif
        @if (! empty($r->progress['sources']))
            <p class="s-muted">Erasure progress:
                @foreach ($r->progress['sources'] as $source => $p)
                    <span class="s-pill">{{ $source }}: {{ $p['status'] }}</span>@if (($p['status'] ?? '') === 'failed') <span>{{ $p['error'] ?? '' }}</span>@endif
                @endforeach
            </p>
        @endif
        @if ($r->details)
            <h2>Details from the person</h2>
            <dl>@foreach ($r->details as $k => $v)<dt class="s-muted">{{ $k }}</dt><dd style="margin:0 0 8px">{{ is_array($v) ? json_encode($v) : $v }}</dd>@endforeach</dl>
        @endif
    </div>

    <div class="s-card">
        <h2>Holds on this person</h2>
        @forelse ($holds as $h)
            <p><span class="s-pill s-warn">{{ $h->kind }}</span> {{ $h->law_ref }} @if ($h->until) · until {{ $h->until->toFormattedDateString() }} @endif
               @if ($h->scope)<br><span class="s-muted">{{ implode(', ', $h->scope) }}</span>@endif</p>
        @empty
            <p class="s-muted">None. Erasure will remove everything.</p>
        @endforelse
    </div>

    @unless ($r->isClosed())
    <div class="s-card">
        <h2>Respond</h2>
        <p class="s-muted">
            @switch($r->type)
                @case('erasure') Completing erases everything not under a hold. Held data is erased when its hold ends. @break
                @case('access') Completing builds the export the person can download. @break
                @case('nomination') Completing records the nominee. @break
                @default Make the change in your system first, then complete.
            @endswitch
        </p>
        <form method="post" action="{{ route('sahmati.admin.request.complete', $r->id) }}">
            @csrf
            <label for="s-msg">Message to the person <span class="s-muted">(optional)</span></label>
            <textarea id="s-msg" name="message" rows="2"></textarea>
            <p><button class="s-btn" type="submit">Complete</button></p>
        </form>
        <form method="post" action="{{ route('sahmati.admin.request.reject', $r->id) }}">
            @csrf
            <div class="s-row">
                <label for="s-reason" style="margin:0">Reject because</label>
                <select id="s-reason" name="reason" style="width:auto" required>
                    @foreach ($reasons as $reason)<option value="{{ $reason }}">{{ str_replace('_', ' ', $reason) }}</option>@endforeach
                </select>
                <input type="text" name="note" placeholder="Note shown to the person" style="flex:1">
                <button class="s-btn s-danger" type="submit">Reject</button>
            </div>
        </form>
    </div>
    @else
    <div class="s-card">
        <h2>Response sent</h2>
        @php($resp = $r->response ?? [])
        @if (isset($resp['erased']))<p>Erased: {{ implode(', ', $resp['erased']) ?: 'nothing' }}</p>@endif
        @if (! empty($resp['holds']))<p>Kept under hold: {{ collect($resp['holds'])->map(fn ($h) => $h['kind'].($h['law_ref'] ? ' ('.$h['law_ref'].')' : ''))->join(', ') }}</p>@endif
        @if ($r->rejected_reason)<p>Rejected: {{ str_replace('_', ' ', $r->rejected_reason) }} {{ $r->rejected_note }}</p>@endif
        @if (isset($resp['export']))<p class="s-muted">Export {{ is_array($resp['export']) ? 'available to the person' : 'erased' }}.</p>@endif
    </div>
    @endunless

    @if ($history->count() > 1)
    <div class="s-card">
        <h2>Other requests from this person</h2>
        <table><tbody>
        @foreach ($history->where('id', '!=', $r->id) as $other)
            <tr><td><a href="{{ route('sahmati.admin.request', $other->id) }}">{{ ucfirst($other->type) }}</a></td><td>{{ $other->status }}</td><td>{{ $other->created_at->toFormattedDateString() }}</td></tr>
        @endforeach
        </tbody></table>
    </div>
    @endif
</div></div>
@endsection
