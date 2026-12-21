{{--
    Consent choices for a sign-up or settings form. Put inside your own <form>.
    <x-sahmati::consent-form :purposes="['marketing', 'analytics']" />
    Then in the controller: Sahmati::ui()->recordChoices($user, ['marketing','analytics'], $request->input('sahmati_consents', []), $request);
--}}
@props(['purposes' => null, 'name' => 'sahmati_consents', 'showNotice' => true])
@php
    $centre = app(\Sahmati\Laravel\Ui\PrivacyCentre::class);
    $keys = $purposes ?? $centre->consentPurposes();
    $notices = app(\Sahmati\Laravel\Notices\NoticeManager::class);
    $notice = collect($keys)->map(fn ($k) => $notices->current($k))->filter()->first();
    $chosen = (array) old($name, []);
@endphp
@include('sahmati::partials.styles')
<fieldset class="sahmati" {{ $attributes->merge(['style' => 'border:0;padding:0;margin:0']) }}>
    <legend style="font-weight:600;margin-bottom:6px">Optional uses of your data</legend>
    @if ($showNotice && $notice)
        <details style="margin-bottom:8px"><summary class="s-muted" style="cursor:pointer">Read the notice (version {{ $notice->version }})</summary>
            <div class="s-notice" style="margin-top:8px">{!! \Illuminate\Support\Str::markdown($notice->body, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div></details>
    @endif
    @foreach ($keys as $key)
        @php($p = config("sahmati.purposes.{$key}"))
        <label class="s-choice">
            <input type="checkbox" name="{{ $name }}[]" value="{{ $key }}" @checked(in_array($key, $chosen, true))>
            <span><strong>{{ $p['name'] ?? $key }}</strong>@if (! empty($p['description'])) · {{ $p['description'] }}@endif
                <br><span class="s-muted">Uses: {{ implode(', ', $p['data_items'] ?? []) }}</span></span>
        </label>
    @endforeach
    <p class="s-muted" style="margin:6px 0 0">Nothing is ticked for you. You can change these any time on your privacy page.</p>
</fieldset>
