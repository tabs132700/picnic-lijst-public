<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" @if (request()->cookie('theme') === 'dark') data-theme="dark" @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Conocido Bestel System</title>
    <meta name="theme-color" content="#070B18">
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <link rel="icon" href="{{ asset('img/icon-192.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('img/icon-192.png') }}">
    <link rel="stylesheet" href="{{ asset('css/picnic.css') }}?v={{ filemtime(public_path('css/picnic.css')) }}">
</head>
<body>
<div id="app"
     class="shell"
     data-search-url="{{ route('picnic.search') }}"
     data-products-url="{{ url('/picnic/products') }}"
     data-low-url="{{ url('/low-products') }}"
     data-picnic-url="{{ url('/picnic') }}"
     data-favorites-url="{{ url('/favorites') }}"
     data-admin="{{ $isAdmin ? 1 : 0 }}"
     data-notes-url="{{ url('/notes') }}"
     data-account-url="{{ url('/account') }}"
     data-pin-url="{{ route('pin.show') }}"
     data-wishes-url="{{ url('/wishes') }}"
     data-budget-url="{{ url('/budget') }}"
     data-lists-url="{{ url('/lists') }}">

    {{-- Sidebar --}}
    <nav class="sidebar" id="sidebar" aria-label="{{ __('Hoofdmenu') }}">
        <div class="brand">
            <img src="{{ asset('img/conocido-logo-wit.png') }}" alt="Conocido" width="158" height="31">
            <span class="brand-name">Bestel System</span>
        </div>
        <ul class="nav">
            <li><a href="#overview" class="nav-item active" data-nav="overview">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 11 8-7 8 7v9h-5.500v-6h-5v6H4z"/></svg>
                <span class="nav-label">{{ __('Overzicht') }}</span></a></li>
            <li><a href="#lists" class="nav-item" data-nav="lists">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6h11M9 12h11M9 18h11M4 6h.01M4 12h.01M4 18h.01"/></svg>
                <span class="nav-label">{{ __('Lijsten') }}</span></a></li>
            <li><a href="#search" class="nav-item" data-nav="search">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/></svg>
                <span class="nav-label">{{ __('Zoeken') }}</span></a></li>
            <li><a href="#browse" class="nav-item" data-nav="browse">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5"/></svg>
                <span class="nav-label">{{ __('Categorieën') }}</span></a></li>
            <li><a href="#deals" class="nav-item" data-nav="deals">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12.500 3.500H20V11l-8.800 8.800a1.500 1.500 0 0 1-2.100 0l-5.400-5.400a1.500 1.500 0 0 1 0-2.100z"/><path d="M16 8h.01"/></svg>
                <span class="nav-label">{{ __('Acties') }}</span></a></li>
            <li><a href="#favorites" class="nav-item" data-nav="favorites">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20s-7.500-4.600-7.500-10.200A4.300 4.300 0 0 1 12 7.200a4.300 4.300 0 0 1 7.500 2.600C19.500 15.400 12 20 12 20z"/></svg>
                <span class="nav-label">{{ __('Favorieten') }}</span></a></li>
            <li><a href="#recipes" class="nav-item" data-nav="recipes">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3v7a2.5 2.5 0 0 1-5 0V3M4.5 3v18M17 13V3c-2.500 1-4 3.500-4 7v3h4zm0 0v8" transform="translate(2.500 0)"/></svg>
                <span class="nav-label">{{ __('Recepten') }}</span></a></li>
            @if ($cartEnabled)
                <li><a href="#cart" class="nav-item" data-nav="cart">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4h2.200l2.300 11h10l2-8H6.200"/><circle cx="9" cy="19" r="1.300"/><circle cx="16.500" cy="19" r="1.300"/></svg>
                    <span class="nav-label">{{ __('Winkelmand') }}</span></a></li>
            @endif
        </ul>
    </nav>
    <button type="button" class="sidebar-toggle" id="sidebar-toggle" aria-controls="sidebar" aria-expanded="true" title="{{ __('Menu inklappen') }}">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 7-5 5 5 5"/></svg>
        <span class="visually-hidden">{{ __('Menu in- of uitklappen') }}</span>
    </button>

    {{-- Top bar --}}
    <header class="topbar">
        <div class="top-search">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/></svg>
            <label for="search-input" class="visually-hidden">{{ __('Zoek een product bij Picnic') }}</label>
            <input id="search-input" type="search" autocomplete="off" maxlength="100" placeholder="{{ __('Zoek een product…') }}">
            <button type="button" id="open-scan" class="top-scan" title="{{ __('Barcode scannen') }}" aria-label="{{ __('Barcode scannen') }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8V5h3M17 5h3v3M20 16v3h-3M7 19H4v-3M8 9v6M11 9v6M13.500 9v6M16 9v6"/></svg>
            </button>
        </div>
        <div class="top-meta">
            @include('partials.preferences')
            <button type="button" class="top-link top-tool" data-open-prefs title="{{ __('Naam en voorkeuren') }}" aria-label="{{ __('Naam en voorkeuren') }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h9M17 7h3M4 17h3M11 17h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/></svg>
            </button>
            @if ($isAdmin)
                <a href="#account" class="top-link top-account" data-nav="account">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20c1.2-3.6 4-5 7-5s5.8 1.4 7 5"/></svg>
                    <span>{{ __('Account') }}</span>
                </a>
            @else
                <button type="button" id="worker-sign-out" class="top-link top-account">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 4H5v16h5M14 8l4 4-4 4M18 12H9"/></svg>
                    <span>{{ __('Afmelden') }}</span>
                </button>
            @endif
            <span class="top-link">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M3.5 12h17M12 3.5c2.5 2.6 2.5 14.4 0 17M12 3.5c-2.5 2.6-2.5 14.4 0 17"/></svg>
                picnic.app/nl
            </span>
        </div>
    </header>

    {{-- Main --}}
    <main class="main" id="lists">
        <p id="list-message" class="message" role="status" aria-live="polite"></p>
        <div id="reminder" class="reminder" role="status" hidden></div>

        <section data-view="overview">
            <h1>{{ __('Overzicht') }}</h1>
            <p class="count" data-target-list></p>
            <div class="cards">
                <article class="card card-dark">
                    <h2>{{ __('Volgende bezorging') }}</h2>
                    <div id="ov-delivery" aria-live="polite"></div>
                </article>
                <article class="card">
                    <h2>{{ __('Je winkelmand') }}</h2>
                    <div id="ov-cart" aria-live="polite"></div>
                </article>
                <article class="card">
                    <h2>{{ __('Bijna op') }}</h2>
                    <div id="ov-low" aria-live="polite"></div>
                </article>
                <article class="card">
                    <h2>{{ __('Standaardbestelling') }}</h2>
                    <div id="ov-standard" aria-live="polite"></div>
                </article>
                <article class="card">
                    <h2>{{ __('Aanvragen') }}</h2>
                    <form id="wish-form" class="note-form">
                        <label for="wish-input" class="visually-hidden">{{ __('Wat heb je nodig?') }}</label>
                        <input id="wish-input" maxlength="255" autocomplete="off" placeholder="{{ __('Wat heb je nodig?') }}">
                        <button type="submit" class="btn btn-primary">{{ __('Vraag aan') }}</button>
                    </form>
                    <button type="button" id="wish-name" class="text-btn" data-open-prefs hidden>{{ __('Zet je naam erbij') }}</button>
                    <p id="wishes-status" class="status" role="status" aria-live="polite"></p>
                    <ul id="ov-wishes" class="mini wishes"></ul>
                </article>
                <article class="card">
                    <h2>{{ __('Notities') }}</h2>
                    <form id="note-form" class="note-form">
                        <label for="note-input" class="visually-hidden">{{ __('Nieuwe notitie') }}</label>
                        <input id="note-input" maxlength="500" autocomplete="off" placeholder="{{ __('Nieuwe notitie…') }}">
                        <button type="submit" class="btn btn-primary">{{ __('Bewaar') }}</button>
                    </form>
                    <p id="notes-status" class="status" role="status" aria-live="polite"></p>
                    <ul id="ov-notes" class="mini"></ul>
                </article>
                <article class="card card-wide">
                    <h2>{{ __('Probeer eens') }}</h2>
                    <div class="foods">
                        <div id="ov-food-product" aria-live="polite"></div>
                        <div id="ov-food-recipe" aria-live="polite"></div>
                    </div>
                </article>
                <article class="card card-wide">
                    <h2>{{ __('Favorieten') }}</h2>
                    <div id="ov-favorites" aria-live="polite"></div>
                </article>
                <article class="card card-wide">
                    <h2>{{ __('In de aanbieding') }}</h2>
                    <p id="ov-deals-status" class="status" role="status" aria-live="polite"></p>
                    <ul id="ov-deals" class="tiles"></ul>
                    <button type="button" id="ov-all-deals" class="btn">{{ __('Alle acties bekijken') }}</button>
                </article>
            </div>
        </section>

        <section data-view="lists" hidden>
        <h1>{{ __('Bestellijsten') }}</h1>
        <p class="count" id="list-count">{{ __('0 lijsten totaal') }}</p>

        <div class="toolbar">
            <div class="toolbar-left">
                <button type="button" id="new-list" class="btn btn-primary">{{ __('Nieuwe lijst') }}</button>
                <button type="button" id="focus-search" class="btn">{{ __('Product zoeken') }}</button>
            </div>
            <div class="toolbar-right">
                <label for="list-filter" class="visually-hidden">{{ __('Lijst zoeken') }}</label>
                <div class="find">
                    <input id="list-filter" type="search" placeholder="{{ __('Lijst zoeken…') }}" autocomplete="off">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/></svg>
                </div>
            </div>
        </div>

        <div class="table" role="table" aria-label="{{ __('Bestellijsten') }}">
            <div class="thead" role="row">
                <span class="col-toggle" role="columnheader" aria-hidden="true">
                    <svg viewBox="0 0 24 24"><path d="m7 14 5-5 5 5M7 19l5-5 5 5"/></svg>
                </span>
                <span class="col-name" role="columnheader">{{ __('Lijstnaam') }} <span aria-hidden="true">↑</span></span>
                <span class="col-status" role="columnheader">{{ __('Status') }}</span>
                <span class="col-count" role="columnheader">{{ __('Producten') }}</span>
                <span class="col-total" role="columnheader">{{ __('Totaal') }}</span>
                <span class="col-actions" role="columnheader"><span class="visually-hidden">{{ __('Knoppen') }}</span></span>
            </div>
            <div id="list-rows"></div>
        </div>
        </section>

        <section data-view="browse" hidden>
            <h1 id="browse-title">{{ __('Categorieën') }}</h1>
            <p class="count" data-target-list></p>
            <button type="button" id="browse-back" class="btn" hidden>{{ __('← Terug') }}</button>
            <p id="browse-status" class="status" role="status" aria-live="polite"></p>
            <ul id="browse-tiles" class="cats"></ul>
            @include('partials.sort')
            <button type="button" class="text-btn" data-filter-note data-open-prefs></button>
            <ul id="browse-products" class="tiles"></ul>
        </section>

        @if ($isAdmin)
        <section data-view="account" hidden>
            <h1>{{ __('Account') }}</h1>
            <p id="account-status" class="status" role="status" aria-live="polite"></p>
            <div class="cards account">
                <article class="card">
                    <h2>{{ __('Picnic-account') }}</h2>
                    <p id="account-state" class="account-state"></p>
                    <p id="account-email"></p>
                    <form id="code-send">
                        <p>{{ __('Picnic stuurt je een code om in te loggen.') }}</p>
                        <div class="account-actions">
                            <button type="submit" class="btn btn-primary" value="SMS">{{ __('Code via sms') }}</button>
                            <button type="submit" class="btn" value="EMAIL">{{ __('Code via e-mail') }}</button>
                        </div>
                    </form>
                    <form id="code-verify" hidden>
                        <label for="code-input">{{ __('Code van Picnic') }}</label>
                        <div class="account-actions">
                            <input id="code-input" class="account-input" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{4,8}" maxlength="8" required>
                            <button type="submit" class="btn btn-primary">{{ __('Inloggen') }}</button>
                        </div>
                    </form>
                    <button type="button" id="picnic-disconnect" class="btn" hidden>{{ __('Uitloggen bij Picnic') }}</button>
                </article>
                <article class="card card-wide">
                    <h2>{{ __('Uitgaven bij Picnic') }}</h2>
                    <p id="spending-status" class="status" role="status" aria-live="polite"></p>
                    <div id="spending"></div>
                </article>
                <article class="card">
                    <h2>{{ __('Samen gebruiken') }}</h2>
                    <p>{{ __('Open dit adres op een telefoon, tablet of koelkast met dezelfde wifi. Iedereen met de pincode ziet dezelfde lijsten en winkelmand.') }}</p>
                    <p id="account-address" class="account-address"></p>
                    <button type="button" id="copy-address" class="btn">{{ __('Adres kopiëren') }}</button>
                </article>
                <article class="card">
                    <h2>{{ __('Dit apparaat') }}</h2>
                    <p id="account-device"></p>
                    <div class="account-actions">
                        <button type="button" id="install-app" class="btn" hidden>{{ __('Installeren als app') }}</button>
                        <button type="button" id="sign-out" class="btn">{{ __('Afmelden') }}</button>
                    </div>
                </article>
                <article class="card">
                    <h2>{{ __('Pincodes') }}</h2>
                    <p>{{ __('Elke pincode heeft eigen rechten. Na een wijziging moeten apparaten met de oude code opnieuw inloggen.') }}</p>
                    <form id="pins-form" class="setup-form">
                        <label for="new-admin-pin">{{ __('Nieuwe pincode beheerder') }}</label>
                        <input id="new-admin-pin" type="password" inputmode="numeric" autocomplete="new-password" maxlength="12" pattern="[0-9]{6,12}" placeholder="{{ __('Blijft hetzelfde') }}">
                        <label for="new-worker-pin">{{ __('Nieuwe pincode medewerker') }}</label>
                        <input id="new-worker-pin" type="password" inputmode="numeric" autocomplete="new-password" maxlength="12" pattern="[0-9]{6,12}">
                        <button type="submit" class="btn">{{ __('Pincodes bewaren') }}</button>
                    </form>
                    <a class="btn" href="{{ route('setup.show') }}">{{ __('Stap-voor-stap instellen') }}</a>
                </article>
                <article class="card card-double">
                    <h2>{{ __('API-sleutels') }}</h2>
                    <p>{{ __('Met een sleutel kan een andere app of een AI-assistent producten zoeken, lijsten vullen en producten in je Picnic-winkelmand zetten. Bestellen kan niet. Geef elke app een eigen sleutel en verwijder wat je niet meer gebruikt.') }}</p>
                    <form id="key-form" class="note-form">
                        <label for="key-name" class="visually-hidden">{{ __('Voor welke app is de sleutel?') }}</label>
                        <input id="key-name" maxlength="60" autocomplete="off" placeholder="{{ __('Voor welke app?') }}" required>
                        <button type="submit" class="btn btn-primary">{{ __('Maak sleutel') }}</button>
                    </form>
                    <div id="key-new" class="key-new" hidden>
                        <p><strong>{{ __('Kopieer deze sleutel nu.') }}</strong> {{ __('Je ziet hem maar één keer. Deel hem met niemand.') }}</p>
                        <code id="key-value"></code>
                        <button type="button" class="btn" data-copy="key-value">{{ __('Kopiëren') }}</button>
                    </div>
                    <ul id="key-list" class="mini"></ul>
                    <details>
                        <summary>{{ __('Zo werkt de API') }}</summary>
                        <p>{{ __('Stuur de sleutel mee in elke aanvraag:') }} <code>{{ __('Authorization: Bearer JOUW_SLEUTEL') }}</code></p>
                        <p>{{ __('Alle functies:') }} <code>GET <span data-address></span>/api/v1/tools</code></p>
                        <p>{{ __('Een functie gebruiken:') }} <code>POST <span data-address></span>/api/v1/tools/search_products</code> {{ __('met') }} <code>{"query": "melk"}</code></p>
                    </details>
                </article>
                <article class="card card-wide">
                    <h2>{{ __('Budget per bestelling') }}</h2>
                    <p>{{ __('Iedereen ziet een waarschuwing als een lijst of de winkelmand duurder is. Bestellen blijft mogelijk.') }}</p>
                    <form id="budget-form" class="note-form budget-form">
                        <label for="budget-input" class="visually-hidden">{{ __('Maximaal bedrag in euro') }}</label>
                        <input id="budget-input" inputmode="decimal" maxlength="9" autocomplete="off" placeholder="{{ __('Bijv. 75. Leeg is geen budget.') }}">
                        <button type="submit" class="btn">{{ __('Bewaren') }}</button>
                    </form>
                </article>
                <article class="card card-wide">
                    <h2>{{ __('Koppel je AI-assistent') }}</h2>
                    <p>{{ __('Laat een AI-assistent zoeken en je lijsten vullen. Maak eerst hierboven een sleutel. Dit is het adres:') }}</p>
                    <div class="copy-row"><code id="mcp-address"></code><button type="button" class="btn" data-copy="mcp-address">{{ __('Kopiëren') }}</button></div>
                    <details>
                        <summary>Claude Code</summary>
                        <p>{{ __('Voer dit uit in een terminal en vervang JOUW_SLEUTEL:') }}</p>
                        <div class="copy-row"><code id="mcp-code"></code><button type="button" class="btn" data-copy="mcp-code">{{ __('Kopiëren') }}</button></div>
                    </details>
                    <details>
                        <summary>{{ __('Andere apps') }}</summary>
                        <p>{{ __('Elke app die een MCP-server via HTTP met een eigen header ondersteunt, werkt. Gebruik het adres hierboven en de header') }} <code>{{ __('Authorization: Bearer JOUW_SLEUTEL') }}</code>.</p>
                    </details>
                    <details>
                        <summary>{{ __('Claude en ChatGPT op internet') }}</summary>
                        <p>{{ __('Dit werkt nog niet. Die kunnen alleen verbinden met een website die op internet staat en een eigen inlogscherm voor assistenten heeft.') }}</p>
                    </details>
                    <h3>{{ __('Probeer dit te vragen') }}</h3>
                    <ul class="ask">
                        <li>{{ __('“Zoek halfvolle melk en zet er 2 op mijn lijst.”') }}</li>
                        <li>{{ __('“Welke acties zijn er nu?”') }}</li>
                        <li>{{ __('“Zoek een airfryer-recept en zet de ingrediënten op een nieuwe lijst.”') }}</li>
                        <li>{{ __('“Wat zit er nu in mijn winkelmand?”') }}</li>
                    </ul>
                </article>
            </div>
        </section>
        @endif

        <section data-view="favorites" hidden>
            <h1>{{ __('Favorieten') }}</h1>
            <p class="count" data-target-list></p>
            <p id="favorites-status" class="status" role="status" aria-live="polite"></p>
            @include('partials.sort')
            <button type="button" class="text-btn" data-filter-note data-open-prefs></button>
            <ul id="favorites" class="tiles"></ul>
        </section>

        <section data-view="deals" hidden>
            <h1>{{ __('Acties') }}</h1>
            <p class="count" data-target-list></p>
            <div id="deal-cats" class="chips" role="group" aria-label="{{ __('Kies een categorie') }}"></div>
            <p id="deals-status" class="status" role="status" aria-live="polite"></p>
            @include('partials.sort')
            <button type="button" class="text-btn" data-filter-note data-open-prefs></button>
            <ul id="deals" class="tiles"></ul>
        </section>

        <section data-view="recipes" hidden>
            <h1>{{ __('Recepten') }}</h1>
            <p class="count">{{ __('Kies een recept en zet de ingrediënten in één keer op je lijst.') }}</p>
            <form id="recipe-search" class="save-row" role="search">
                <label for="recipe-input" class="visually-hidden">{{ __('Zoek een recept') }}</label>
                <input id="recipe-input" type="search" maxlength="100" autocomplete="off" placeholder="{{ __('Bijv. pasta of curry') }}">
                <button type="submit" class="btn btn-primary">{{ __('Recept zoeken') }}</button>
            </form>
            <div id="recipe-filters" class="chips" role="group" aria-label="{{ __('Soort recept') }}"></div>
            <div class="filter-time">
                <label for="recipe-time-max">{{ __('Klaar in') }}</label>
                <select id="recipe-time-max">
                    <option value="">{{ __('Alle tijden') }}</option>
                    <option value="15">{{ __('Maximaal 15 minuten') }}</option>
                    <option value="20">{{ __('Maximaal 20 minuten') }}</option>
                    <option value="30">{{ __('Maximaal 30 minuten') }}</option>
                    <option value="45">{{ __('Maximaal 45 minuten') }}</option>
                </select>
            </div>
            <p id="recipes-status" class="status" role="status" aria-live="polite"></p>
            <ul id="recipes" class="recipes"></ul>
        </section>

        @if ($cartEnabled)
            <section data-view="cart" hidden>
                <h1>{{ __('Winkelmand') }}</h1>
                <p class="count">{{ __('Dit zit nu in je winkelmand bij Picnic.') }} @if ($isAdmin) {{ __('Wat je hier weghaalt, is daar ook weg.') }} @endif</p>
                <button type="button" id="cart-refresh" class="btn">{{ __('Vernieuwen') }}</button>
                <p id="cart-status" class="status" role="status" aria-live="polite"></p>
                <div id="cart" class="cart"></div>
            </section>
        @endif
    </main>
</div>

{{-- Product information, opened by double-clicking a photo --}}
<dialog id="product-dialog" class="product" aria-labelledby="product-title">
    <div class="product-head">
        <h2 id="product-title"></h2>
        <button type="button" class="icon-btn" id="product-close" aria-label="{{ __('Sluiten') }}">
            <svg viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg>
        </button>
    </div>
    <div class="product-body">
        <div class="product-photos">
            <img id="product-photo" alt="">
            <div id="product-thumbs" class="product-thumbs"></div>
        </div>
        <div class="product-info">
            <p id="product-sub" class="product-sub"></p>
            <div class="account-actions">
                <button type="button" id="product-favorite" class="btn" aria-pressed="false">{{ __('Bij favorieten') }}</button>
                <button type="button" id="product-low" class="btn" aria-pressed="false">{{ __('Bijna op?') }}</button>
                <button type="button" id="product-wish" class="btn">{{ __('Vraag aan') }}</button>
            </div>
            <p id="product-status" class="status" role="status" aria-live="polite"></p>
            <div id="product-details"></div>
        </div>
    </div>
</dialog>

{{-- What this device remembers: a name, allergies and the rest screen --}}
<dialog id="prefs-dialog" class="product narrow" aria-labelledby="prefs-title">
    <div class="product-head">
        <h2 id="prefs-title">{{ __('Naam en voorkeuren') }}</h2>
        <button type="button" class="icon-btn" data-close aria-label="{{ __('Sluiten') }}">
            <svg viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg>
        </button>
    </div>
    <form id="prefs-form" class="dialog-body">
        <p>{{ __('Dit geldt alleen voor dit apparaat.') }}</p>
        <div class="setup-form">
            <label for="pref-name">{{ __('Jouw naam') }}</label>
            <input id="pref-name" maxlength="40" autocomplete="off" placeholder="{{ __('Leeg op een gedeeld apparaat') }}">
            <p class="note">{{ __('Komt bij wat je op een lijst zet of aanvraagt. Iedereen met de pincode ziet dat.') }}</p>
        </div>
        <h3>{{ __('Verberg producten met') }}</h3>
        <div id="pref-allergens" class="checks" role="group" aria-label="{{ __('Verberg producten met') }}"></div>
        <p class="note">{{ __('Werkt bij zoeken, categorieën, acties en favorieten, niet bij recepten. Het komt uit de tekst van Picnic en die kan fout of onvolledig zijn. Controleer bij een allergie altijd de verpakking.') }}</p>
        <h3>{{ __('Rustscherm') }}</h3>
        <div class="checks checks-one"><label><input type="checkbox" id="pref-rest"> {{ __('Na 5 minuten bezorging, notities en wat bijna op is groot laten zien') }}</label></div>
        <div class="account-actions">
            <button type="submit" class="btn btn-primary">{{ __('Bewaren') }}</button>
            <button type="button" id="rest-now" class="btn">{{ __('Rustscherm bekijken') }}</button>
        </div>
    </form>
</dialog>

{{-- Barcode: a photo works without https, a live camera does not --}}
<dialog id="scan-dialog" class="product narrow" aria-labelledby="scan-title">
    <div class="product-head">
        <h2 id="scan-title">{{ __('Barcode scannen') }}</h2>
        <button type="button" class="icon-btn" data-close aria-label="{{ __('Sluiten') }}">
            <svg viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg>
        </button>
    </div>
    <div class="dialog-body">
        <p>{{ __('Maak van dichtbij een scherpe foto van de streepjescode. Of typ het nummer dat eronder staat.') }}</p>
        <input type="file" id="scan-file" accept="image/*" capture="environment" hidden>
        <button type="button" id="scan-photo" class="btn btn-primary">{{ __('Foto maken') }}</button>
        <form id="scan-form" class="note-form">
            <label for="scan-input" class="visually-hidden">{{ __('Nummer onder de streepjescode') }}</label>
            <input id="scan-input" inputmode="numeric" maxlength="20" autocomplete="off" placeholder="{{ __('Nummer onder de streepjescode') }}">
            <button type="submit" class="btn">{{ __('Zoek op') }}</button>
        </form>
        <p id="scan-status" class="status" role="status" aria-live="polite"></p>
        <p class="count" data-target-list></p>
        <ul id="scan-result" class="tiles"></ul>
    </div>
</dialog>

{{-- Rest screen: big text for a device that is always on, such as a fridge --}}
<dialog id="ask-dialog" class="ask-box" aria-labelledby="ask-title" aria-describedby="ask-text">
    <span class="ask-icon" aria-hidden="true">
        <svg class="ask-question" viewBox="0 0 24 24"><path d="M9 9.200a3 3 0 1 1 4.300 2.700c-.9.5-1.300 1-1.300 2.100M12 17.500v.1"/></svg>
        <svg class="ask-bin" viewBox="0 0 24 24"><path d="M5 7h14M10 7V4.500h4V7M7 7l.8 12.500h8.400L17 7M10.500 10.500v5.500M13.500 10.500v5.500"/></svg>
    </span>
    <h2 id="ask-title"></h2>
    <p id="ask-text"></p>
    <ul id="ask-items" class="ask-items"></ul>
    <p id="ask-note" class="ask-note"></p>
    <div class="ask-buttons">
        <button type="button" id="ask-no" class="btn"></button>
        <button type="button" id="ask-yes" class="btn btn-primary"></button>
    </div>
</dialog>

<dialog id="rest" class="rest" aria-label="{{ __('Rustscherm') }}">
    <button type="button" id="rest-close">
        <span id="rest-content"></span>
        <span class="rest-hint">{{ __('Tik om verder te gaan') }}</span>
    </button>
</dialog>

{{-- Recipe, with its ingredients as products --}}
<dialog id="recipe-dialog" class="product" aria-labelledby="recipe-title">
    <div class="product-head">
        <h2 id="recipe-title"></h2>
        <button type="button" class="icon-btn" id="recipe-close" aria-label="{{ __('Sluiten') }}">
            <svg viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg>
        </button>
    </div>
    <div class="product-body">
        <div class="product-photos recipe-photo">
            <img id="recipe-photo" alt="">
            <p id="recipe-description"></p>
        </div>
        <div class="product-info">
            <div class="recipe-bar">
                <p id="recipe-time" class="product-sub"></p>
                <div class="stepper" role="group" aria-label="{{ __('Aantal personen') }}">
                    <button type="button" id="portions-dec" aria-label="{{ __('Eén persoon minder') }}">−</button>
                    <span class="item-qty portions"><span id="portions"></span> {{ __('pers.') }}</span>
                    <button type="button" id="portions-inc" aria-label="{{ __('Eén persoon meer') }}">+</button>
                </div>
            </div>
            <p id="recipe-status" class="status" role="status" aria-live="polite"></p>
            <div id="recipe-body"></div>
        </div>
    </div>
    <div class="recipe-foot">
        <span><strong id="recipe-total"></strong><span data-target-list></span></span>
        <button type="button" id="recipe-add" class="btn btn-primary">{{ __('Op lijst zetten') }}</button>
    </div>
</dialog>

{{-- Expanded panel (moved under the active row by JS) --}}
<template id="detail-template">
    <div class="detail" id="detail">
        <aside class="detail-side">
            <div class="preview" id="preview" aria-hidden="true"></div>
            <section class="stats">
                <h2>{{ __('Overzicht') }}</h2>
                <dl>
                    <div><dt>{{ __('Producten') }}</dt><dd id="stat-count">0</dd></div>
                    <div><dt>{{ __('Totaal') }}</dt><dd id="grand-total">€ 0,00</dd></div>
                </dl>
                <p id="list-budget" class="budget" hidden></p>
                <p class="note">
                    {{ __('Prijzen zijn van het moment waarop je het product toevoegde. Het assortiment en de prijzen hangen af van het bezorgadres van het Picnic-account. Acties zoals “2+1 gratis” zitten nog niet in dit totaal.') }}
                </p>
                @if ($cartEnabled)
                    <button type="button" id="to-cart" class="btn btn-primary">{{ __('In Picnic-winkelmand zetten') }}</button>
                @endif
            </section>
        </aside>

        <div class="detail-main">
            <div class="tabs" role="tablist">
                <button type="button" role="tab" class="tab" data-tab="items" id="tab-items">{{ __('Producten') }}</button>
                <button type="button" role="tab" class="tab" data-tab="search" id="tab-search">{{ __('Zoeken') }}</button>
                <button type="button" role="tab" class="tab" data-tab="settings" id="tab-settings">{{ __('Instellingen') }}</button>
            </div>

            <section class="tab-panel" data-panel="items" role="tabpanel" aria-labelledby="tab-items">
                <h3>{{ __('Op deze lijst') }}</h3>
                <ul id="list-items" class="tiles tiles-items"></ul>
                <p id="list-empty" class="empty">{{ __('Je lijst is nog leeg. Zoek bovenaan een product en klik op “Toevoegen”.') }}</p>
            </section>

            <section class="tab-panel" data-panel="search" role="tabpanel" aria-labelledby="tab-search" hidden>
                <h3 id="search-heading">{{ __('Zoekresultaten') }}</h3>
                <p id="search-status" class="status" role="status" aria-live="polite">{{ __('Typ bovenaan minstens 2 tekens om te zoeken.') }}</p>
                @include('partials.sort')
                <button type="button" class="text-btn" data-filter-note data-open-prefs></button>
                <ul id="results" class="tiles"></ul>
            </section>

            <section class="tab-panel" data-panel="settings" role="tabpanel" aria-labelledby="tab-settings" hidden>
                <h3>{{ __('Lijst bewaren') }}</h3>
                <form id="save-form" class="save-form">
                    <label for="list-name">{{ __('Naam van de lijst') }}</label>
                    <div class="save-row">
                        <input id="list-name" type="text" maxlength="100" placeholder="{{ __('Bijv. Weekboodschappen') }}" required>
                        <button type="submit" class="btn btn-primary">{{ __('Lijst bewaren') }}</button>
                    </div>
                </form>
                <h3 class="danger-heading">{{ __('Opnieuw gebruiken') }}</h3>
                <button type="button" id="copy-list" class="btn">{{ __('Lijst kopiëren') }}</button>
                @if ($isAdmin)
                    <button type="button" id="standard-list" class="btn">{{ __('Maak standaardbestelling') }}</button>
                    <h3 class="danger-heading">{{ __('Status') }}</h3>
                    <div id="list-status" class="chips" role="group" aria-label="{{ __('Status') }}">
                        <button type="button" class="chip" data-status="open">{{ __('Open') }}</button>
                        <button type="button" class="chip" data-status="done">{{ __('Klaar') }}</button>
                        <button type="button" class="chip" data-status="cancelled">{{ __('Geannuleerd') }}</button>
                    </div>
                    <p class="note">{{ __('Aan een lijst die klaar of geannuleerd is, wordt niets meer toegevoegd.') }}</p>
                    <h3 class="danger-heading">{{ __('Verwijderen') }}</h3>
                    <button type="button" id="delete-list" class="btn btn-danger">{{ __('Deze lijst verwijderen') }}</button>
                @endif
            </section>
        </div>
    </div>
</template>

<template id="row-template">
    <div class="row" role="row" tabindex="0">
        <span class="col-toggle" aria-hidden="true">
            <svg viewBox="0 0 24 24"><path d="m9 6 6 6-6 6"/></svg>
        </span>
        <span class="col-name"><span class="row-icon" aria-hidden="true"></span><span class="row-name"></span><span class="row-flag"></span></span>
        <span class="col-status"><span class="dot"></span><span class="row-status"></span></span>
        <span class="col-count"><span class="row-count"></span> <small>{{ __('st.') }}</small></span>
        <span class="col-total row-total"></span>
        <span class="col-actions">
            <button type="button" class="icon-btn row-search" title="{{ __('Product zoeken') }}" aria-label="{{ __('Product zoeken') }}">
                <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/></svg>
            </button>
            <button type="button" class="icon-btn row-settings" title="{{ __('Instellingen') }}" aria-label="{{ __('Instellingen') }}">
                <svg viewBox="0 0 24 24"><path d="M6 4v16M12 4v16M18 4v16"/><circle cx="6" cy="9" r="2"/><circle cx="12" cy="15" r="2"/><circle cx="18" cy="8" r="2"/></svg>
            </button>
        </span>
    </div>
</template>

<template id="result-template">
    <li class="tile tile-result">
        <button type="button" class="heart" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20s-7.500-4.600-7.500-10.200A4.300 4.300 0 0 1 12 7.200a4.300 4.300 0 0 1 7.500 2.600C19.500 15.400 12 20 12 20z"/></svg></button>
        <span class="tile-icon" role="button" tabindex="0" title="{{ __('Dubbelklik (of tik) voor alle informatie') }}"><img alt="" loading="lazy" width="40" height="40"></span>
        <span class="tile-text">
            <span class="tile-title"></span>
            <span class="tile-sub"></span>
            <span class="tile-order">
                <input type="number" class="qty-input" inputmode="numeric" min="1" max="999" value="1">
                <button type="button" class="tile-add">{{ __('Toevoegen') }}</button>
            </span>
        </span>
    </li>
</template>

<template id="item-template">
    <li class="tile tile-item">
        <span class="tile-icon" role="button" tabindex="0" title="{{ __('Dubbelklik (of tik) voor alle informatie') }}"><img alt="" loading="lazy" width="40" height="40"></span>
        <span class="tile-text">
            <span class="tile-title"></span>
            <span class="tile-sub"></span>
        </span>
        <span class="stepper" role="group">
            <button type="button" class="item-dec" aria-label="{{ __('Eén minder') }}">−</button>
            <input type="number" class="item-qty qty-input" inputmode="numeric" min="1" max="999">
            <button type="button" class="item-inc" aria-label="{{ __('Eén meer') }}">+</button>
        </span>
        <span class="item-total"></span>
        <button type="button" class="item-remove icon-btn" aria-label="{{ __('Verwijderen') }}">
            <svg viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg>
        </button>
    </li>
</template>

@include('partials.i18n')
<script src="{{ asset('js/barcode.js') }}?v={{ filemtime(public_path('js/barcode.js')) }}" defer></script>
<script src="{{ asset('js/sort.js') }}?v={{ filemtime(public_path('js/sort.js')) }}" defer></script>
<script src="{{ asset('js/picnic.js') }}?v={{ filemtime(public_path('js/picnic.js')) }}" defer></script>
</body>
</html>
