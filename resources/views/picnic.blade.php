<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Boodschappenlijst – Picnic</title>
    <link rel="stylesheet" href="{{ asset('css/picnic.css') }}">
</head>
<body>
<div id="app"
     class="layout"
     data-search-url="{{ route('picnic.search') }}"
     data-lists-url="{{ url('/lists') }}">

    <main class="search-panel" aria-labelledby="search-title">
        <header class="panel-header">
            <h1 id="search-title">Producten zoeken</h1>
            <p class="muted">Zoek in het assortiment van Picnic en stel je bestellijst samen.</p>
        </header>

        <div class="search-box">
            <label for="search-input" class="visually-hidden">Zoek een product</label>
            <input id="search-input" type="search" autocomplete="off" maxlength="100"
                   placeholder="Zoek een product, bijv. koffie of bananen">
        </div>

        <p id="search-status" class="status" role="status" aria-live="polite">Typ minstens 2 tekens om te zoeken.</p>

        <ul id="results" class="results" aria-label="Zoekresultaten"></ul>
    </main>

    <aside class="list-panel" aria-labelledby="list-title">
        <header class="panel-header list-header">
            <h2 id="list-title">Bestellijst</h2>
            <div class="list-picker">
                <label for="list-select" class="visually-hidden">Opgeslagen lijsten</label>
                <select id="list-select">
                    <option value="">Opgeslagen lijsten…</option>
                </select>
                <button type="button" id="new-list" class="button-secondary">Nieuwe lijst</button>
            </div>
        </header>

        <p id="list-message" class="status" role="status" aria-live="polite"></p>

        <ul id="list-items" class="list-items" aria-label="Producten op de lijst"></ul>
        <p id="list-empty" class="muted empty">Je lijst is nog leeg. Zoek een product en klik op “Toevoegen”.</p>

        <div class="totals">
            <span>Totaal</span>
            <strong id="grand-total">€ 0,00</strong>
        </div>
        <p class="note">
            Prijzen zijn van het moment waarop je het product toevoegde. Het assortiment en de
            prijzen hangen af van het bezorgadres van het Picnic-account.
        </p>

        <form id="save-form" class="save-form">
            <label for="list-name">Naam van de lijst</label>
            <div class="save-row">
                <input id="list-name" type="text" maxlength="100" placeholder="Bijv. Weekboodschappen" required>
                <button type="submit">Lijst bewaren</button>
            </div>
        </form>

        <button type="button" id="delete-list" class="button-link danger" hidden>Deze lijst verwijderen</button>
    </aside>
</div>

<template id="result-template">
    <li class="card">
        <div class="card-image"><img alt="" loading="lazy" width="120" height="120"></div>
        <div class="card-body">
            <h3 class="card-name"></h3>
            <p class="card-unit muted"></p>
            <p class="card-price"></p>
        </div>
        <button type="button" class="card-add">Toevoegen</button>
    </li>
</template>

<template id="item-template">
    <li class="item">
        <img class="item-image" alt="" loading="lazy" width="48" height="48">
        <div class="item-body">
            <span class="item-name"></span>
            <span class="item-meta muted"></span>
        </div>
        <div class="stepper" role="group">
            <button type="button" class="item-dec" aria-label="Eén minder">−</button>
            <span class="item-qty" aria-live="polite"></span>
            <button type="button" class="item-inc" aria-label="Eén meer">+</button>
        </div>
        <span class="item-total"></span>
        <button type="button" class="item-remove button-link" aria-label="Verwijderen">✕</button>
    </li>
</template>

<script src="{{ asset('js/picnic.js') }}" defer></script>
</body>
</html>
