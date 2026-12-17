<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" @if (request()->cookie('theme') === 'dark') data-theme="dark" @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('Instellen | Conocido Bestel System') }}</title>
    <meta name="theme-color" content="#070B18">
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <link rel="icon" href="{{ asset('img/icon-192.png') }}">
    <link rel="stylesheet" href="{{ asset('css/picnic.css') }}?v={{ filemtime(public_path('css/picnic.css')) }}">
</head>
<body class="setup-page">
<div class="corner">@include('partials.preferences')</div>
<main class="setup" id="setup" data-account-url="{{ url('/account') }}" data-done-url="{{ url('/setup/done') }}" data-home-url="{{ route('home') }}">
    <img src="{{ asset('img/conocido-logo-wit.png') }}" alt="Conocido" width="158" height="31">
    <h1>{{ __('Welkom bij het Bestel System') }}</h1>
    <p class="setup-intro">{{ __('In drie stappen klaar voor gebruik.') }}</p>
    <ol class="setup-steps" aria-label="{{ __('Stappen') }}">
        <li aria-current="step">{{ __('Pincodes') }}</li>
        <li>{{ __('Picnic koppelen') }}</li>
        <li>{{ __('App openen') }}</li>
    </ol>

    <section class="card" data-step="1">
        <h2>{{ __('Kies twee pincodes') }}</h2>
        <p><strong>{{ __('Beheerder:') }}</strong> {{ __('mag alles, ook Account, sleutels en instellingen.') }}</p>
        <p><strong>{{ __('Medewerker:') }}</strong> {{ __('mag zoeken, lijsten vullen en in de winkelmand zetten. Geen toegang tot Account, en kan geen lijsten of producten in de winkelmand verwijderen.') }}</p>
        <form id="setup-pins" class="setup-form">
            <label for="admin-pin">{{ __('Pincode beheerder') }}</label>
            <input id="admin-pin" type="password" inputmode="numeric" autocomplete="new-password" minlength="6" maxlength="12" pattern="[0-9]{6,12}"
                   placeholder="{{ $hasAdminPin ? __('Leeg laten: code blijft hetzelfde') : __('6 tot 12 cijfers') }}" @required(! $hasAdminPin)>
            <label for="worker-pin">{{ __('Pincode medewerker') }}</label>
            <input id="worker-pin" type="password" inputmode="numeric" autocomplete="new-password" minlength="6" maxlength="12" pattern="[0-9]{6,12}"
                   placeholder="{{ $hasWorkerPin ? __('Leeg laten: code blijft hetzelfde') : __('6 tot 12 cijfers (mag later)') }}">
            <label class="setup-show"><input type="checkbox" id="show-pins"> {{ __('Pincodes tonen') }}</label>
            <button type="submit" class="btn btn-primary">{{ __('Volgende') }}</button>
        </form>
    </section>

    <section class="card" data-step="2" hidden>
        <h2>{{ __('Koppel Picnic') }}</h2>
        <p id="setup-state" class="account-state"></p>
        <p id="setup-email"></p>
        <form id="setup-link" class="setup-form" hidden>
            <p>{{ __('Log één keer in met je Picnic-account. Je wachtwoord wordt versleuteld bewaard op de computer waar deze app draait, en alleen naar Picnic gestuurd.') }}</p>
            <label for="picnic-email">{{ __('E-mailadres') }}</label>
            <input id="picnic-email" type="email" autocomplete="username" maxlength="255" required>
            <label for="picnic-password">{{ __('Wachtwoord') }}</label>
            <input id="picnic-password" type="password" autocomplete="current-password" maxlength="255" required>
            <button type="submit" class="btn btn-primary">{{ __('Koppelen') }}</button>
        </form>
        <p id="setup-blocked" hidden>{{ __('Koppelen kan alleen op de computer waar de app op draait, of via een beveiligd adres (https).') }}</p>
        <form id="setup-send" hidden>
            <p>{{ __('Picnic stuurt je een code om in te loggen.') }}</p>
            <div class="account-actions">
                <button type="submit" class="btn btn-primary" value="SMS">{{ __('Code via sms') }}</button>
                <button type="submit" class="btn" value="EMAIL">{{ __('Code via e-mail') }}</button>
            </div>
        </form>
        <form id="setup-verify" hidden>
            <label for="setup-code">{{ __('Code van Picnic') }}</label>
            <div class="account-actions">
                <input id="setup-code" class="account-input" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{4,8}" maxlength="8" required>
                <button type="submit" class="btn btn-primary">{{ __('Inloggen') }}</button>
            </div>
        </form>
        <div class="account-actions">
            <button type="button" id="setup-next" class="btn">{{ __('Overslaan') }}</button>
            <button type="button" id="setup-other" class="btn" hidden>{{ __('Ander account koppelen') }}</button>
        </div>
    </section>

    <section class="card" data-step="3" hidden>
        <h2>{{ __('Open de app waar je wilt') }}</h2>
        <p><strong>{{ __('Op deze computer:') }}</strong> {{ __('klik in Chrome of Edge op het installatie-icoon rechts in de adresbalk. De app krijgt dan een eigen venster en staat in het startmenu.') }}</p>
        <button type="button" id="setup-install" class="btn" hidden>{{ __('Nu installeren') }}</button>
        <p><strong>{{ __('Op een telefoon, tablet of koelkast') }}</strong> {{ __('met dezelfde wifi: open dit adres en typ een pincode.') }}</p>
        <p id="setup-address" class="account-address"></p>
        <p>{{ __('Gebruik op een gedeeld scherm, zoals de koelkast, de pincode van de medewerker.') }}</p>
        <button type="button" id="setup-done" class="btn btn-primary">{{ __('Klaar, open de app') }}</button>
    </section>

    <p id="setup-status" class="status" role="status" aria-live="polite"></p>
</main>
@include('partials.i18n')
<script src="{{ asset('js/setup.js') }}?v={{ filemtime(public_path('js/setup.js')) }}" defer></script>
</body>
</html>
