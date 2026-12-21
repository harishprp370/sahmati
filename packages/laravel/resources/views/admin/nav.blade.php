<nav class="s-tabs" aria-label="Privacy console">
    <a href="{{ route('sahmati.admin.index') }}" @if (request()->routeIs('sahmati.admin.index', 'sahmati.admin.request')) aria-current="page" @endif>Requests</a>
    <a href="{{ route('sahmati.admin.breaches') }}" @if (request()->routeIs('sahmati.admin.breach*')) aria-current="page" @endif>Breaches</a>
    <a href="{{ route('sahmati.admin.processors') }}" @if (request()->routeIs('sahmati.admin.processors')) aria-current="page" @endif>Processors</a>
</nav>
