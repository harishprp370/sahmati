@extends(config('sahmati.ui.layout') ?? 'sahmati::layout')
@section('title', 'Processors')
@section('content')
@include('sahmati::partials.styles')
<div class="sahmati"><div class="s-wrap">
    @include('sahmati::admin.nav')
    @include('sahmati::partials.flash')
    <div class="s-card">
        <h2>Processor notifications</h2>
        <p class="s-muted">When someone withdraws consent or is erased, the processors set up with <code>notify</code> are told automatically (s.6(6), s.8(7)(b)). This is your proof.</p>
        <div class="s-row">
            @forelse ($configured as $key => $p)
                <span class="s-pill">{{ $p['name'] ?? $key }} · {{ isset($p['notify']['webhook']) ? 'webhook' : 'custom' }}</span>
            @empty
                <span class="s-muted">No processor has a <code>notify</code> setting yet. Those you tell yourself won't appear here.</span>
            @endforelse
            @if ($failed)
                <form class="s-inline" method="post" action="{{ route('sahmati.admin.processors.retry') }}" style="margin-left:auto">@csrf
                    <button class="s-btn s-danger" type="submit">Retry {{ $failed }} failed</button></form>
            @endif
        </div>
    </div>
    <div class="s-card">
        <p class="s-muted">Show:
            @foreach (['' => 'All', 'pending' => 'Pending', 'delivered' => 'Delivered', 'failed' => 'Failed'] as $k => $label)
                <a href="?status={{ $k }}" @if ((string) $status === $k) aria-current="page" style="font-weight:600" @endif>{{ $label }}</a>
            @endforeach</p>
        <table>
            <thead><tr><th scope="col">When</th><th scope="col">Processor</th><th scope="col">Why</th><th scope="col">Person</th><th scope="col">Status</th><th scope="col">Tries</th></tr></thead>
            <tbody>
            @forelse ($notifications as $n)
                <tr>
                    <td>{{ $n->created_at->format('j M Y H:i') }}</td>
                    <td>{{ config("sahmati.processors.{$n->processor}.name", $n->processor) }}</td>
                    <td>{{ $n->event === 'consent.withdrawn' ? 'Consent withdrawn ('.($n->payload['purpose'] ?? '').')' : 'Erase' }}</td>
                    <td>{{ class_basename($n->principal_type) }} #{{ $n->principal_id }}</td>
                    <td><span class="s-pill {{ ['delivered' => 's-ok', 'failed' => 's-no'][$n->status] ?? 's-warn' }}">{{ $n->status }}</span>
                        @if ($n->last_error)<br><span class="s-muted">{{ \Illuminate\Support\Str::limit($n->last_error, 90) }}</span>@endif</td>
                    <td>{{ $n->attempts }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="s-muted">Nothing sent yet.</td></tr>
            @endforelse
            </tbody>
        </table>
        {{ $notifications->links() }}
    </div>
</div></div>
@endsection
