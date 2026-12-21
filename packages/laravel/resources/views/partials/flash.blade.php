@if (session('sahmati.status')) <div class="s-flash" role="status">{{ session('sahmati.status') }}</div> @endif
@if (session('sahmati.error')) <div class="s-flash s-error" role="alert">{{ session('sahmati.error') }}</div> @endif
@if (isset($errors) && $errors->any()) <div class="s-flash s-error" role="alert">{{ $errors->first() }}</div> @endif
