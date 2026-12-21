@extends(config('sahmati.ui.layout') ?? 'sahmati::layout')

@section('title', 'Your privacy')

@section('content')
@include('sahmati::partials.styles')
@php($o = $overview)
<div class="sahmati"><div class="s-wrap">
    @include('sahmati::partials.flash')

    <div class="s-card">
        <h1>Your privacy</h1>
        <p class="s-muted">Manage what we may use your data for, see your consent history, and make requests.
            <a href="{{ route('sahmati.notice') }}">Read our privacy notice</a>.</p>
        @if ($o['is_child'])
            <p class="s-flash s-error">This is a child account. A verified parent or guardian must give consent.</p>
        @endif
        @if ($o['restricted'])
            <p class="s-flash s-error">You asked us to erase your data. We have stopped using it except where the law requires us to keep it.</p>
        @endif
    </div>

    <section class="s-card" aria-labelledby="s-consents">
        <h2 id="s-consents">What you've agreed to</h2>
        @if (empty($o['consents']))
            <p class="s-muted">We don't use your data for anything that needs your consent.</p>
        @else
        <table>
            <thead><tr><th scope="col">Use</th><th scope="col">Status</th><th scope="col"><span class="s-muted">Change</span></th></tr></thead>
            <tbody>
            @foreach ($o['consents'] as $c)
                <tr>
                    <td><strong>{{ $c['name'] }}</strong>
                        @if ($c['description'])<br><span class="s-muted">{{ $c['description'] }}</span>@endif
                        <br><span class="s-muted">Data: {{ implode(', ', $c['data_items']) }}</span></td>
                    <td>
                        @if ($c['child_blocked']) <span class="s-pill s-no">not allowed for children</span>
                        @elseif ($c['allowed']) <span class="s-pill s-ok">on</span>
                        @else <span class="s-pill">{{ $c['state'] === 'none' ? 'not asked' : 'off' }}</span>
                        @endif
                    </td>
                    <td>
                        @unless ($c['child_blocked'] || $o['restricted'])
                        <form class="s-inline" method="post" action="{{ route('sahmati.consent', $c['purpose']) }}">
                            @csrf
                            @if ($c['state'] === 'granted')
                                <input type="hidden" name="action" value="withdraw">
                                <button class="s-btn s-outline" type="submit">Turn off</button>
                            @else
                                <input type="hidden" name="action" value="grant">
                                <button class="s-btn" type="submit">Turn on</button>
                            @endif
                        </form>
                        @endunless
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="s-muted">Turning something off is as easy as turning it on, and takes effect straight away.</p>
        @endif
    </section>

    @if (! empty($o['request_types']))
    <section class="s-card" aria-labelledby="s-requests">
        <h2 id="s-requests">Make a request</h2>
        <form method="post" action="{{ route('sahmati.requests.store') }}">
            @csrf
            <label for="s-type">What would you like?</label>
            <select id="s-type" name="type" required>
                @foreach ($o['request_types'] as $type)
                    <option value="{{ $type }}">{{ [
                        'access' => 'A copy of my data, and who it was shared with',
                        'correction' => 'Correct my data',
                        'completion' => 'Complete my data',
                        'update' => 'Update my data',
                        'erasure' => 'Erase my data',
                        'grievance' => 'Raise a complaint',
                        'nomination' => 'Nominate someone to act for me',
                    ][$type] ?? $type }}</option>
                @endforeach
            </select>
            <label for="s-message">Details <span class="s-muted">(optional)</span></label>
            <textarea id="s-message" name="message" rows="3" maxlength="2000"></textarea>
            @if (in_array('nomination', $o['request_types'], true))
                <details><summary class="s-muted">For a nomination</summary>
                    <label for="s-nname">Nominee's name</label><input id="s-nname" type="text" name="nominee_name" maxlength="200">
                    <label for="s-ncontact">Nominee's email or phone</label><input id="s-ncontact" type="text" name="nominee_contact" maxlength="200">
                </details>
            @endif
            <p><button class="s-btn" type="submit">Send request</button></p>
        </form>

        @if (! empty($o['requests']))
            <table>
                <thead><tr><th scope="col">Request</th><th scope="col">Status</th><th scope="col">Reply due</th><th scope="col"></th></tr></thead>
                <tbody>
                @foreach ($o['requests'] as $r)
                    <tr>
                        <td>{{ ucfirst($r['type']) }}<br><span class="s-muted">{{ \Illuminate\Support\Carbon::parse($r['created_at'])->toFormattedDateString() }}</span></td>
                        <td><span class="s-pill {{ $r['status'] === 'completed' ? 's-ok' : ($r['status'] === 'rejected' ? 's-no' : '') }}">{{ str_replace('_', ' ', $r['status']) }}</span>
                            @if ($r['rejected_reason'])<br><span class="s-muted">Reason: {{ str_replace('_', ' ', $r['rejected_reason']) }}</span>@endif</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($r['due_at'])->toFormattedDateString() }}</td>
                        <td>@if ($r['downloadable'])<a class="s-btn s-outline" href="{{ route('sahmati.requests.download', $r['id']) }}">Download</a>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </section>
    @endif

    <section class="s-card" aria-labelledby="s-history">
        <h2 id="s-history">Consent history</h2>
        <p class="s-muted">A permanent record of every choice you've made.</p>
        <table>
            <thead><tr><th scope="col">When (UTC)</th><th scope="col">Use</th><th scope="col">Choice</th><th scope="col">Where</th></tr></thead>
            <tbody>
            @forelse ($history->sortByDesc('at') as $h)
                <tr><td>{{ $h->at->format('j M Y, H:i') }}</td>
                    <td>{{ config("sahmati.purposes.{$h->purpose_key}.name", $h->purpose_key) }}</td>
                    <td>{{ ['grant' => 'Agreed', 'deny' => 'Declined', 'withdraw' => 'Withdrew'][$h->action] ?? $h->action }}</td>
                    <td class="s-muted">{{ $h->source ?? '' }}</td></tr>
            @empty
                <tr><td colspan="4" class="s-muted">No choices recorded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </section>

    <p class="s-muted">Questions or complaints: {{ $o['contact'] }}. If you're not satisfied with our reply, you can complain to the Data Protection Board of India.</p>
</div></div>
@endsection
