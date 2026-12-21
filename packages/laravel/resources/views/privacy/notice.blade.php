@extends(config('sahmati.ui.layout') ?? 'sahmati::layout')

@section('title', 'Privacy notice')

@section('content')
@include('sahmati::partials.styles')
<div class="sahmati"><div class="s-wrap">
    <div class="s-card">
        <h1>Privacy notice</h1>
        @if ($notice)
            <p class="s-muted">Version {{ $notice->version }} · published {{ $notice->published_at?->toFormattedDateString() }}</p>
            <div class="s-notice">{!! \Illuminate\Support\Str::markdown($notice->body, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
        @else
            <p class="s-muted">No notice has been published yet.</p>
        @endif
    </div>
</div></div>
@endsection
