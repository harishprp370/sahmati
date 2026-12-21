{{--
    Cookie / tracking banner. Add once to your layout: <x-sahmati::banner />
    Purposes come from config('sahmati.ui.banner_purposes'). Requires Route::sahmati().
    Accept and Reject have equal weight, and nothing is pre-ticked.
--}}
@php
    $centre = app(\Sahmati\Laravel\Ui\PrivacyCentre::class);
    $keys = $centre->bannerPurposes();
    $decided = request()->cookie('sahmati_banner') === '1';
@endphp
@if (! empty($keys) && ! $decided)
@include('sahmati::partials.styles')
<div class="sahmati sahmati-banner" role="region" aria-label="Privacy choices">
    <div class="s-card">
        <form method="post" action="{{ route('sahmati.banner') }}">
            @csrf
            <p style="margin:0 0 10px">We'd like to use your data for
                {{ collect($keys)->map(fn ($k) => config("sahmati.purposes.{$k}.name", $k))->join(', ', ' and ') }}.
                It's your choice. <a href="{{ route('sahmati.notice') }}">Privacy notice</a></p>
            <div class="s-row">
                <button class="s-btn" type="submit" name="choice" value="accept">Accept</button>
                <button class="s-btn" type="submit" name="choice" value="reject">Reject</button>
            </div>
            <details><summary>Choose</summary>
                @foreach ($keys as $key)
                    <label class="s-choice"><input type="checkbox" name="purposes[]" value="{{ $key }}">
                        <span><strong>{{ config("sahmati.purposes.{$key}.name", $key) }}</strong> · {{ config("sahmati.purposes.{$key}.description") }}</span></label>
                @endforeach
                <button class="s-btn s-outline" type="submit" name="choice" value="custom">Save my choices</button>
            </details>
        </form>
    </div>
</div>
@endif
