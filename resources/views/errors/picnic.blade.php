<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" @if (request()->cookie('theme') === 'dark') data-theme="dark" @endif>
<head><meta charset="utf-8"><title>{{ __('Picnic niet bereikbaar') }}</title></head>
<body style="font-family: system-ui, sans-serif; padding: 2rem;">
    <p>{{ $message }}</p>
    <p><a href="{{ url('/') }}">{{ __('Terug') }}</a></p>
</body>
</html>
