@extends(config('sahmati.ui.layout') ?? 'sahmati::layout')
@section('title', 'Breaches')
@section('content')
@include('sahmati::partials.styles')
<div class="sahmati"><div class="s-wrap">
    @include('sahmati::admin.nav')
    @include('sahmati::partials.flash')
    <div class="s-card">
        <h2>Record a breach</h2>
        <p class="s-muted">The Board report is due 72 hours after you became aware (Rule 7). Tell the Board and affected people without delay.</p>
        <form method="post" action="{{ route('sahmati.admin.breaches.store') }}">
            @csrf
            <div class="s-row">
                <div style="flex:1"><label for="s-kind">Kind</label>
                    <select id="s-kind" name="kind">@foreach ($kinds as $k)<option>{{ $k }}</option>@endforeach</select></div>
                <div style="flex:1"><label for="s-aware">Became aware at (UTC)</label><input id="s-aware" type="datetime-local" name="aware_at"></div>
                <div style="flex:1"><label for="s-count">People affected (estimate)</label><input id="s-count" type="number" min="0" name="affected_count"></div>
            </div>
            <label for="s-desc">What happened</label>
            <textarea id="s-desc" name="description" rows="3" required></textarea>
            <p><button class="s-btn s-danger" type="submit">Record breach</button></p>
        </form>
    </div>
    <div class="s-card">
        <table>
            <thead><tr><th scope="col">Aware</th><th scope="col">Kind</th><th scope="col">What happened</th><th scope="col">Report due</th><th scope="col">Status</th></tr></thead>
            <tbody>
            @forelse ($breaches as $b)
                @php($late = $b->status === 'open' && $b->report_due_at->isPast())
                <tr>
                    <td>{{ $b->aware_at->format('j M Y H:i') }}</td>
                    <td>{{ $b->kind }}</td>
                    <td><a href="{{ route('sahmati.admin.breach', $b->id) }}">{{ \Illuminate\Support\Str::limit($b->description, 80) }}</a></td>
                    <td>@if ($late)<span class="s-pill s-no">overdue</span> @endif{{ $b->report_due_at->format('j M Y H:i') }}</td>
                    <td><span class="s-pill">{{ $b->status }}</span></td>
                </tr>
            @empty
                <tr><td colspan="5" class="s-muted">No breaches recorded.</td></tr>
            @endforelse
            </tbody>
        </table>
        {{ $breaches->links() }}
    </div>
</div></div>
@endsection
