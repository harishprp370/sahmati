@extends(config('sahmati.ui.layout') ?? 'sahmati::layout')
@section('title', 'Breach')
@section('content')
@include('sahmati::partials.styles')
@php($b = $breach)
<div class="sahmati"><div class="s-wrap">
    @include('sahmati::admin.nav')
    @include('sahmati::partials.flash')
    <div class="s-card">
        <h1>Breach: {{ $b->kind }}</h1>
        <p class="s-muted">Aware {{ $b->aware_at->toDayDateTimeString() }} UTC · report due {{ $b->report_due_at->toDayDateTimeString() }} UTC
            @if ($b->extension_until) (extended) @endif · <span class="s-pill">{{ $b->status }}</span></p>
        <p>{{ $b->description }}</p>
        <p class="s-muted">
            Board told: {{ $b->initial_notice_at?->toDayDateTimeString() ?? 'not yet' }} ·
            Report sent: {{ $b->reported_at?->toDayDateTimeString() ?? 'not yet' }} ·
            People notified: {{ $draft['vi_notifications']['count'] }}
        </p>
    </div>

    @if ($b->status !== 'closed')
    <div class="s-card">
        <h2>Next steps</h2>
        <div class="s-row">
            @if (! $b->initial_notice_at)
            <form class="s-inline" method="post" action="{{ route('sahmati.admin.breach.update', $b->id) }}">@csrf
                <input type="hidden" name="action" value="initial_notice"><button class="s-btn" type="submit">Board told (initial notice)</button></form>
            @endif
            <form class="s-inline s-row" method="post" action="{{ route('sahmati.admin.breach.update', $b->id) }}">@csrf
                <input type="hidden" name="action" value="extend">
                <input type="datetime-local" name="until" required aria-label="Extended deadline" style="width:auto">
                <button class="s-btn s-outline" type="submit">Board allowed more time</button></form>
            @if ($b->status === 'reported')
            <form class="s-inline" method="post" action="{{ route('sahmati.admin.breach.update', $b->id) }}">@csrf
                <input type="hidden" name="action" value="close"><button class="s-btn s-outline" type="submit">Close</button></form>
            @endif
        </div>
        <p class="s-muted">Notify each affected person from your app with <code>Sahmati::breaches()-&gt;notify()</code>; it checks every Rule 7(1) item is included.</p>
    </div>

    @if (! $b->reported_at)
    <div class="s-card">
        <h2>Detailed report to the Board</h2>
        <form method="post" action="{{ route('sahmati.admin.breach.update', $b->id) }}">@csrf
            <input type="hidden" name="action" value="report">
            <label for="s-cause">(ii) Facts and cause</label><textarea id="s-cause" name="cause" rows="2">{{ $b->cause }}</textarea>
            <label for="s-mit">(iii) Measures to mitigate risk</label><textarea id="s-mit" name="mitigation" rows="2">{{ $b->mitigation }}</textarea>
            <label for="s-find">(iv) Findings about who caused it</label><textarea id="s-find" name="findings" rows="2">{{ $b->findings }}</textarea>
            <label for="s-rem">(v) Remedial measures to prevent it happening again</label><textarea id="s-rem" name="remediation" rows="2">{{ $b->remediation }}</textarea>
            <p><button class="s-btn" type="submit">Mark report as sent</button></p>
        </form>
    </div>
    @endif
    @endif

    <div class="s-card">
        <h2>Report draft (Rule 7(2)(b))</h2>
        <pre style="white-space:pre-wrap;font-size:13px;margin:0">{{ json_encode($draft, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
    </div>
</div></div>
@endsection
