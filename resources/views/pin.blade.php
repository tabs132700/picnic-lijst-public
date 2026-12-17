<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" @if (request()->cookie('theme') === 'dark') data-theme="dark" @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Pincode | Conocido Bestel System') }}</title>
    <meta name="theme-color" content="#070B18">
    <link rel="stylesheet" href="{{ asset('css/picnic.css') }}?v={{ filemtime(public_path('css/picnic.css')) }}">
</head>
<body class="pin-page">
<div class="corner">@include('partials.preferences')</div>
<main class="pin-card">
    <img src="{{ asset('img/conocido-logo-wit.png') }}" alt="Conocido" width="158" height="31">
    <h1>Bestel System</h1>
    <form method="post" action="{{ route('pin.store') }}">
        @csrf
        <label for="pin">{{ __('Pincode') }}</label>
        <input id="pin" name="pin" type="password" inputmode="numeric" autocomplete="off" maxlength="12" required autofocus
               @error('pin') aria-invalid="true" aria-describedby="pin-error" @enderror>
        @error('pin')<p id="pin-error" class="pin-error" role="alert">{{ $message }}</p>@enderror
        <button type="submit" class="btn btn-primary">{{ __('Openen') }}</button>
    </form>
</main>
@include('partials.i18n')
</body>
</html>
