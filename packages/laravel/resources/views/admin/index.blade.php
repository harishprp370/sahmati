@extends(config('sahmati.ui.layout') ?? 'sahmati::layout')
@section('title', 'Privacy requests')
@section('content')
@include('sahmati::partials.styles')
<div class="sahmati"><div class="s-wrap">
    @include('sahmati::admin.nav')
    @include('sahmati::partials.flash')
    <div class="s-row" style="margin-bottom:12px">
        <span class="s-pill {{ $overdue ? 's-no' : 's-ok' }}">{{ $overdue }} overdue</span>
        <span class="s-pill {{ $openBreaches ? 's-warn' : 's-ok' }}">{{ $openBreaches }} open breaches</span>
        <span style="margin-left:auto" class="s-muted">Show:
            @foreach (['open' => 'Open', 'closed' => 'Closed', 'all' => 'All'] as $k => $label)
                <a href="?status={{ $k }}" @if ($status === $k) aria-current="page" style="font-weight:600" @endif>{{ $label }}</a>
            @endforeach
        </span>
    </div>
    <div class="s-card">
        <table>
            <thead><tr><th scope="col">Type</th><th scope="col">Person</th><th scope="col">Status</th><th scope="col">Due</th><th scope="col"></th></tr></thead>
            <tbody>
            @forelse ($requests as $r)
                @php($late = ! $r->isClosed() && $r->due_at->isPast())
                <tr>
                    <td>{{ ucfirst($r->type) }}</td>
                    <td>{{ class_basename($r->principal_type) }} #{{ $r->principal_id }}</td>
                    <td><span class="s-pill">{{ str_replace('_', ' ', $r->status) }}</span></td>
                    <td>@if ($late)<span class="s-pill s-no">overdue</span> @endif{{ $r->due_at->toFormattedDateString() }}</td>
                    <td><a class="s-btn s-outline" href="{{ route('sahmati.admin.request', $r->id) }}">Open</a></td>
                </tr>
            @empty
                <tr><td colspan="5" class="s-muted">Nothing here.</td></tr>
            @endforelse
            </tbody>
        </table>
        {{ $requests->links() }}
    </div>
</div></div>
@endsection
